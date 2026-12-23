<?php

namespace App\Http\Controllers;

use App\Models\Allocation;
use App\Models\Season;
use App\Services\AllocationService;
use App\Services\PaymentProcessingLock;
use App\Services\PricingService;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AllocationSwitchController extends Controller
{
    private function authorizeSwitch(Request $request, Allocation $allocation): void
    {
        $user = $request->user();
        $season = $allocation->unitSeason->season;
        abort_if($user->is_deactivated, 403);
        abort_unless($allocation->memberSeason->season_id === $season->id, 409, 'Inconsistent allocation season.');
        abort_unless($allocation->memberSeason->member_id === $user->id
            || $season->owners()->whereKey($user->id)->exists(), 403);
        abort_unless(in_array($season->status, [Season::STATUS_OPEN, Season::STATUS_RESERVED], true), 409, 'This season is not open or reserved.');
        abort_if($allocation->status === Allocation::STATUS_CANCELLED, 409, 'Cancelled allocations cannot be switched.');
    }

    public function show(Request $request, Allocation $allocation, LocationLayoutController $layouts, PricingService $pricing): JsonResponse
    {
        $allocation->load(['memberSeason.member', 'unitSeason.season', 'unitSeason.unit.location']);
        $this->authorizeSwitch($request, $allocation);
        $season = $allocation->unitSeason->season;
        $location = $allocation->unitSeason->unit->location;
        $enrollments = $season->unitSeasons()->whereHas('unit', fn ($query) => $query->where('location_id', $location->id))
            ->with(['allocations' => fn ($query) => $query->where('status', '!=', Allocation::STATUS_CANCELLED)
                ->whereHas('memberSeason', fn ($members) => $members->where('season_id', $season->id))
                ->with('memberSeason.member')])
            ->withExists(['allocations as occupied' => fn ($query) => $query->where('status', '!=', Allocation::STATUS_CANCELLED)])
            ->get()->keyBy('unit_id');
        $units = $location->units()->orderBy('code')->get()->map(function ($unit) use ($enrollments, $allocation, $season, $pricing) {
            $enrollment = $enrollments->get($unit->id);
            $rule = $enrollment && ! $enrollment->occupied
                ? $pricing->resolve($season->id, $enrollment->category, $allocation->memberSeason->category)
                : null;

            return [
                'id' => $unit->id,
                'code' => $unit->code,
                'category' => $enrollment ? $enrollment->category : $unit->category,
                'unit_season_id' => $enrollment?->id,
                'availability' => ! $enrollment ? 'not_enrolled' : ($enrollment->occupied ? 'occupied' : 'available'),
                'current' => $enrollment?->id === $allocation->unit_season_id,
                'holders' => $enrollment ? $enrollment->allocations->map(fn (Allocation $item) =>
                    $item->memberSeason->member->last_name.' '.$item->memberSeason->member->first_name)->unique()->values() : [],
                'price' => $rule?->price,
            ];
        });
        $paid = $this->settled($allocation->id);

        return response()->json([
            'location' => ['name' => $location->name, 'layout' => $layouts->layoutData($location), 'units' => $units],
            'allocation' => [
                'unit_season_id' => $allocation->unit_season_id,
                'amount_due' => $allocation->amount_due,
                'status' => $allocation->status,
                'settled' => (string) $paid->toScale(2),
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function switch(Request $request, Allocation $allocation, AllocationService $allocations, PricingService $pricing): JsonResponse
    {
        $data = $request->validate([
            'unit_season_id' => ['required', 'integer'],
            'expected_unit_season_id' => ['required', 'integer'],
            'expected_amount_due' => ['required', 'numeric', 'min:0'],
            'expected_status' => ['required', 'string'],
            'expected_settled' => ['required', 'numeric', 'min:0'],
            'expected_price' => ['required', 'numeric', 'min:0'],
        ]);

        return DB::transaction(function () use ($request, $allocation, $allocations, $pricing, $data) {
            PaymentProcessingLock::acquire();
            $allocations->lockSeason($allocation->unitSeason->season_id);
            $allocation = Allocation::with(['memberSeason', 'unitSeason.unit', 'unitSeason.season'])->lockForUpdate()->findOrFail($allocation->id);
            $this->authorizeSwitch($request, $allocation);
            $paid = $this->settled($allocation->id);
            abort_unless($allocation->unit_season_id === (int) $data['expected_unit_season_id']
                && $allocation->status === $data['expected_status']
                && BigDecimal::of($allocation->amount_due)->isEqualTo((string) $data['expected_amount_due'])
                && $paid->isEqualTo((string) $data['expected_settled']), 409, 'Allocation or payments changed. Reload and try again.');
            $season = $allocation->unitSeason->season;
            $unit = $season->unitSeasons()->with('unit')->find($data['unit_season_id']);
            abort_unless($unit && $unit->unit->location_id === $allocation->unitSeason->unit->location_id, 422, 'The destination must be in the same location and season.');
            abort_if($unit->id === $allocation->unit_season_id, 422, 'Select a different unit.');
            abort_if($unit->allocations()->where('status', '!=', Allocation::STATUS_CANCELLED)->exists(), 409, 'The destination is already allocated.');
            $rule = $pricing->resolve($season->id, $unit->category, $allocation->memberSeason->category);
            abort_unless($rule, 422, 'No pricing rule matches this unit and member.');
            $price = BigDecimal::of($rule->price);
            abort_unless($price->isEqualTo((string) $data['expected_price']), 409, 'The price changed. Reload and try again.');

            $remaining = $price;
            foreach (DB::table('settlements')->where('allocation_id', $allocation->id)->orderBy('id')->lockForUpdate()->get() as $settlement) {
                $amount = BigDecimal::of((string) $settlement->amount);
                $keep = BigDecimal::min($amount, $remaining);
                if ($keep->isZero()) {
                    DB::table('settlements')->where('id', $settlement->id)->delete();
                } elseif ($keep->isLessThan($amount)) {
                    DB::table('settlements')->where('id', $settlement->id)->update(['amount' => (string) $keep->toScale(2), 'updated_at' => now()]);
                }
                $remaining = $remaining->minus($keep);
            }
            $samePrice = $price->isEqualTo($allocation->amount_due);
            $status = $samePrice && in_array($allocation->status, [Allocation::STATUS_CONFIRMED, Allocation::STATUS_PAID], true)
                ? $allocation->status
                : ($remaining->isZero() ? Allocation::STATUS_CONFIRMED : Allocation::STATUS_PENDING);
            $allocation->forceFill([
                'unit_season_id' => $unit->id,
                'amount_due' => (string) $price->toScale(2),
                'status' => $status,
                'expiry_started_at' => $status === Allocation::STATUS_PENDING ? now() : $allocation->expiry_started_at,
            ])->save();

            return response()->json(['status' => $status]);
        });
    }

    private function settled(int $allocationId): BigDecimal
    {
        $total = BigDecimal::zero();
        foreach (DB::table('settlements')->where('allocation_id', $allocationId)->pluck('amount') as $amount) {
            $total = $total->plus((string) $amount);
        }

        return $total;
    }
}
