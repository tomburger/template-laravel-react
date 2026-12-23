<?php

namespace App\Http\Controllers;

use App\Models\Allocation;
use App\Models\Season;
use App\Services\AllocationService;
use App\Services\AllocationPaymentService;
use App\Services\AllocationSwapService;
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

    public function show(Request $request, Allocation $allocation, LocationLayoutController $layouts, PricingService $pricing, AllocationPaymentService $payments, AllocationSwapService $swaps): JsonResponse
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
        $units = $location->units()->orderBy('code')->get()->map(function ($unit) use ($request, $enrollments, $allocation, $season, $pricing, $swaps) {
            $enrollment = $enrollments->get($unit->id);
            $rule = $enrollment && ! $enrollment->occupied
                ? $pricing->resolve($season->id, $enrollment->category, $allocation->memberSeason->category)
                : null;
            $active = $enrollment?->allocations ?? collect();
            $holder = $active->first();
            $swap = null;
            if ($holder && $active->count() === 1
                && $request->user()->id === $allocation->memberSeason->member_id
                && $holder->id !== $allocation->id) {
                $proposerSnapshot = $swaps->snapshot($allocation, $holder);
                $recipientSnapshot = $swaps->snapshot($holder, $allocation);
                if ($proposerSnapshot && $recipientSnapshot) {
                    $swap = [
                        'allocation_id' => $holder->id,
                        'recipient_name' => $holder->memberSeason->member->last_name.' '.$holder->memberSeason->member->first_name,
                        'recipient_current_price' => $recipientSnapshot['amount_due'],
                        'recipient_settled' => (string) collect($recipientSnapshot['settlements'])
                            ->reduce(fn (BigDecimal $total, array $settlement) => $total->plus($settlement['amount']), BigDecimal::zero())
                            ->toScale(2),
                        'proposer_price' => $proposerSnapshot['new_price'],
                        'recipient_price' => $recipientSnapshot['new_price'],
                        'recipient_status' => $recipientSnapshot['status'],
                        'proposer_fingerprint' => $swaps->fingerprint($proposerSnapshot),
                        'recipient_fingerprint' => $swaps->fingerprint($recipientSnapshot),
                    ];
                }
            }

            return [
                'id' => $unit->id,
                'code' => $unit->code,
                'category' => $enrollment ? $enrollment->category : $unit->category,
                'unit_season_id' => $enrollment?->id,
                'availability' => ! $enrollment ? 'not_enrolled' : ($enrollment->occupied ? 'occupied' : 'available'),
                'current' => $enrollment?->id === $allocation->unit_season_id,
                'holders' => $enrollment ? $active->map(fn (Allocation $item) =>
                    $item->memberSeason->member->last_name.' '.$item->memberSeason->member->first_name)->unique()->values() : [],
                'price' => $rule?->price,
                'swap' => $swap,
            ];
        });
        $paid = $payments->settled($allocation->id);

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

    public function switch(Request $request, Allocation $allocation, AllocationService $allocations, PricingService $pricing, AllocationPaymentService $payments): JsonResponse
    {
        $data = $request->validate([
            'unit_season_id' => ['required', 'integer'],
            'expected_unit_season_id' => ['required', 'integer'],
            'expected_amount_due' => ['required', 'numeric', 'min:0'],
            'expected_status' => ['required', 'string'],
            'expected_settled' => ['required', 'numeric', 'min:0'],
            'expected_price' => ['required', 'numeric', 'min:0'],
        ]);

        return DB::transaction(function () use ($request, $allocation, $allocations, $pricing, $payments, $data) {
            PaymentProcessingLock::acquire();
            $current = Allocation::with('unitSeason')->findOrFail($allocation->id);
            $allocations->lockSeason($current->unitSeason->season_id);
            $allocation = Allocation::with(['memberSeason', 'unitSeason.unit', 'unitSeason.season'])->lockForUpdate()->findOrFail($allocation->id);
            $this->authorizeSwitch($request, $allocation);
            $paid = $payments->settled($allocation->id);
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

            $payments->applyPrice($allocation, $price);
            $allocation->forceFill(['unit_season_id' => $unit->id])->save();

            return response()->json(['status' => $allocation->status]);
        });
    }
}
