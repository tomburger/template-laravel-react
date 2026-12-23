<?php

namespace App\Http\Controllers;

use App\Http\Resources\MemberAllocationData;
use App\Models\Allocation;
use App\Models\Season;
use App\Services\AllocationService;
use App\Services\PaymentProcessingLock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MemberAllocationController extends Controller
{
    /**
     * List the authenticated member's non-cancelled allocations in open and reserved seasons.
     *
     * @endpoint
     * @authenticated
     * @queryParam include_history boolean Include cancelled allocations and allocations in closed seasons.
     * @responseField allocations object[] The member's allocations.
     */
    public function index(Request $request): JsonResponse
    {
        $member = $this->currentMember($request);
        $data = $request->validate(['include_history' => ['sometimes', 'boolean']]);
        $includeHistory = (bool) ($data['include_history'] ?? false);
        $query = $this->visibleAllocations($member->id, $includeHistory);
        if (! $includeHistory) {
            $query->where('status', '!=', Allocation::STATUS_CANCELLED);
        }
        $allocations = $query
            ->with(['memberSeason.season', 'unitSeason.unit.location'])
            ->orderByDesc('id')
            ->get()
            ->map(fn (Allocation $allocation) => MemberAllocationData::fromAllocation($allocation));

        return response()->json(['allocations' => $allocations]);
    }

    /**
     * Cancel the authenticated member's pending or confirmed allocation.
     *
     * @endpoint
     * @authenticated
     * @urlParam allocation integer required The allocation ID.
     */
    public function cancel(Request $request, int $allocation, AllocationService $allocations): JsonResponse
    {
        $member = $this->currentMember($request);
        $visible = $this->visibleAllocations($member->id)->whereKey($allocation);
        abort_unless((clone $visible)->exists(), 404);

        DB::transaction(function () use ($visible, $allocation, $allocations) {
            PaymentProcessingLock::acquire();
            $current = Allocation::with('unitSeason')->findOrFail($allocation);
            $allocations->lockSeason($current->unitSeason->season_id);
            $locked = (clone $visible)->lockForUpdate()->find($allocation);
            abort_unless($locked && in_array($locked->status, [Allocation::STATUS_PENDING, Allocation::STATUS_CONFIRMED], true),
                409, 'This allocation can no longer be cancelled.');
            $locked->update(['status' => Allocation::STATUS_CANCELLED]);
        });

        return response()->json(['status' => Allocation::STATUS_CANCELLED]);
    }

    private function visibleAllocations(int $memberId, bool $includeClosed = false): Builder
    {
        $statuses = [Season::STATUS_OPEN, Season::STATUS_RESERVED];
        if ($includeClosed) {
            $statuses[] = Season::STATUS_CLOSED;
        }

        return Allocation::query()->whereHas('memberSeason', function (Builder $query) use ($memberId, $statuses) {
            $query->where('member_id', $memberId)
                ->whereHas('season', fn (Builder $season) => $season->whereIn('status', $statuses));
        });
    }
}
