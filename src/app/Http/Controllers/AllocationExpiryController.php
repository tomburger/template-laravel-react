<?php

namespace App\Http\Controllers;

use App\Models\Allocation;
use App\Models\Season;
use App\Services\PaymentProcessingLock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AllocationExpiryController extends Controller
{
    public function preview(Season $season): JsonResponse
    {
        $unchecked = DB::table('payments')->where('source', 'bank')->whereNull('settlement_checked_at')->count();
        $allocations = $season->allocation_expiry_days === null
            ? collect()
            : $this->eligible($season)->with(['memberSeason.member', 'unitSeason.unit.location'])->orderBy('id')->get()
                ->map(function (Allocation $allocation) {
                    $member = $allocation->memberSeason->member;
                    $unit = $allocation->unitSeason->unit;

                    return [
                        'id' => $allocation->id,
                        'member_name' => $member->last_name.' '.$member->first_name,
                        'unit_code' => $unit->code,
                        'location_name' => $unit->location->name,
                        'created_at' => $allocation->created_at->toISOString(),
                    ];
                });

        return response()->json([
            'enabled' => $season->allocation_expiry_days !== null,
            'unchecked_payments' => $unchecked,
            'allocations' => $allocations,
        ]);
    }

    public function expire(Request $request, Season $season): JsonResponse
    {
        $data = $request->validate([
            'allocation_ids' => 'required|array|min:1',
            'allocation_ids.*' => 'required|integer|distinct|min:1',
        ]);

        return DB::transaction(function () use ($data, $season) {
            PaymentProcessingLock::acquire();
            $season = Season::whereKey($season->id)->lockForUpdate()->firstOrFail();
            if ($season->allocation_expiry_days === null) {
                return response()->json(['code' => 'expiry_disabled'], 409);
            }
            if (DB::table('payments')->where('source', 'bank')->whereNull('settlement_checked_at')->exists()) {
                return response()->json(['code' => 'unchecked_payments'], 409);
            }

            $ids = $data['allocation_ids'];
            $eligible = $this->eligible($season)->whereIn('allocations.id', $ids)->lockForUpdate()->get();
            if ($eligible->count() !== count($ids)) {
                return response()->json(['code' => 'preview_changed'], 409);
            }
            foreach ($eligible as $allocation) {
                $allocation->update(['status' => Allocation::STATUS_CANCELLED]);
            }

            return response()->json(['cancelled' => $eligible->count()]);
        });
    }

    private function eligible(Season $season): Builder
    {
        return Allocation::query()
            ->whereHas('unitSeason', fn ($query) => $query->where('season_id', $season->id))
            ->where('status', Allocation::STATUS_PENDING)
            ->where('amount_due', '>', 0)
            ->whereRaw('COALESCE(expiry_started_at, created_at) <= ?', [now()->utc()->subHours($season->allocation_expiry_days * 24)])
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('settlements')
                ->whereColumn('settlements.allocation_id', 'allocations.id'));
    }
}
