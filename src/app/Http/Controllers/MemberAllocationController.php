<?php

namespace App\Http\Controllers;

use App\Http\Resources\MemberAllocationData;
use App\Models\Allocation;
use App\Models\Season;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
    public function cancel(Request $request, int $allocation): JsonResponse
    {
        $member = $this->currentMember($request);
        $visible = $this->visibleAllocations($member->id)->whereKey($allocation);
        abort_unless((clone $visible)->exists(), 404);

        $updated = $visible
            ->whereIn('status', [Allocation::STATUS_PENDING, Allocation::STATUS_CONFIRMED])
            ->update(['status' => Allocation::STATUS_CANCELLED]);
        abort_unless($updated, 409, 'This allocation can no longer be cancelled.');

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
