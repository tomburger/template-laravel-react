<?php

namespace App\Http\Controllers;

use App\Models\Allocation;
use App\Models\AllocationSwapRequest;
use App\Models\Season;
use App\Services\AllocationPaymentService;
use App\Services\AllocationService;
use App\Services\AllocationSwapService;
use App\Services\PaymentProcessingLock;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AllocationSwapController extends Controller
{
    public function store(Request $request, Allocation $allocation, AllocationService $allocations, AllocationSwapService $swaps): JsonResponse
    {
        $data = $request->validate([
            'recipient_allocation_id' => ['required', 'integer'],
            'proposer_fingerprint' => ['required', 'string', 'size:64'],
            'recipient_fingerprint' => ['required', 'string', 'size:64'],
        ]);

        return DB::transaction(function () use ($request, $allocation, $allocations, $swaps, $data) {
            PaymentProcessingLock::acquire();
            $current = Allocation::with('unitSeason')->findOrFail($allocation->id);
            $allocations->lockSeason($current->unitSeason->season_id);
            $records = Allocation::whereIn('id', [$allocation->id, $data['recipient_allocation_id']])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $proposer = $records->get($allocation->id);
            $recipient = $records->get((int) $data['recipient_allocation_id']);
            abort_unless($proposer && $recipient, 404);
            abort_if($request->user()->is_deactivated, 403);
            abort_unless($proposer->memberSeason()->value('member_id') === $request->user()->id, 403);

            $proposerSnapshot = $swaps->snapshot($proposer, $recipient);
            $recipientSnapshot = $swaps->snapshot($recipient, $proposer);
            abort_unless($proposerSnapshot && $recipientSnapshot, 409, 'The allocations cannot be swapped. Reload and try again.');
            abort_unless($swaps->fingerprint($proposerSnapshot) === $data['proposer_fingerprint']
                && $swaps->fingerprint($recipientSnapshot) === $data['recipient_fingerprint'], 409, 'The allocation, payments or price changed. Reload and try again.');

            $swap = AllocationSwapRequest::create([
                'season_id' => $proposerSnapshot['season_id'],
                'proposer_id' => $request->user()->id,
                'recipient_id' => $recipientSnapshot['member_id'],
                'proposer_allocation_id' => $proposer->id,
                'recipient_allocation_id' => $recipient->id,
                'proposer_snapshot' => $proposerSnapshot,
                'recipient_snapshot' => $recipientSnapshot,
            ]);

            return response()->json(['request' => $swaps->present($swap)], 201);
        });
    }

    public function inbox(Request $request, AllocationSwapService $swaps): JsonResponse
    {
        abort_if($request->user()->is_deactivated, 403);
        $userId = $request->user()->id;
        $requests = AllocationSwapRequest::with(['season:id,name', 'proposer:id,name', 'recipient:id,name'])
            ->where('status', AllocationSwapRequest::STATUS_PENDING)
            ->where(fn ($query) => $query->where('proposer_id', $userId)
                ->orWhere('recipient_id', $userId))
            ->orderByDesc('created_at')
            ->get()
            ->filter(function (AllocationSwapRequest $swap) use ($swaps) {
                if ($swaps->isCurrent($swap)) {
                    return true;
                }
                $swaps->invalidate($swap);

                return false;
            })
            ->map(fn (AllocationSwapRequest $swap) => $swaps->present($swap) + [
                'direction' => $swap->recipient_id === $userId ? 'incoming' : 'outgoing',
            ])
            ->values();

        return response()->json(['requests' => $requests])->header('Cache-Control', 'no-store');
    }

    public function show(Request $request, AllocationSwapRequest $allocationSwap, AllocationSwapService $swaps, LocationLayoutController $layouts): JsonResponse
    {
        $this->authorizeParticipant($request, $allocationSwap);
        abort_unless($allocationSwap->status === AllocationSwapRequest::STATUS_PENDING, 409, 'This swap request is no longer pending.');
        if (! $swaps->isCurrent($allocationSwap)) {
            $swaps->invalidate($allocationSwap);

            return response()->json(['message' => 'The allocation, payments or price changed. This request is no longer valid.'], 409);
        }

        $allocationSwap->load([
            'season',
            'proposerAllocation.memberSeason.member',
            'proposerAllocation.unitSeason.unit.location',
            'recipientAllocation.memberSeason.member',
            'recipientAllocation.unitSeason.unit.location',
        ]);
        $proposer = $allocationSwap->proposerAllocation;
        $recipient = $allocationSwap->recipientAllocation;
        $season = $allocationSwap->season;
        $location = $proposer->unitSeason->unit->location;
        $enrollments = $season->unitSeasons()
            ->whereHas('unit', fn ($query) => $query->where('location_id', $location->id))
            ->with(['allocations' => fn ($query) => $query
                ->where('status', '!=', Allocation::STATUS_CANCELLED)
                ->whereHas('memberSeason', fn ($members) => $members->where('season_id', $season->id))
                ->with('memberSeason.member')])
            ->get()
            ->keyBy('unit_id');
        $proposedUnits = [
            $allocationSwap->proposer_snapshot['unit_season_id'] => 'swap_proposer',
            $allocationSwap->recipient_snapshot['unit_season_id'] => 'swap_recipient',
        ];
        $units = $location->units()->orderBy('code')->get()->map(function ($unit) use ($enrollments, $proposedUnits) {
            $enrollment = $enrollments->get($unit->id);
            $active = $enrollment?->allocations ?? collect();

            return [
                'id' => $unit->id,
                'code' => $unit->code,
                'category' => $enrollment ? $enrollment->category : $unit->category,
                'availability' => ! $enrollment ? 'not_enrolled' : ($active->isNotEmpty() ? 'occupied' : 'available'),
                'highlight' => $enrollment ? ($proposedUnits[$enrollment->id] ?? null) : null,
                'holders' => $active->map(fn (Allocation $item) =>
                    $item->memberSeason->member->last_name.' '.$item->memberSeason->member->first_name)->unique()->values(),
            ];
        });

        $proposerSettled = $this->settledAmount($allocationSwap->proposer_snapshot);
        $recipientSettled = $this->settledAmount($allocationSwap->recipient_snapshot);

        return response()->json([
            'request' => $swaps->present($allocationSwap),
            'location' => [
                'name' => $location->name,
                'layout' => $layouts->layoutData($location),
                'units' => $units,
            ],
            'proposer' => [
                'name' => $proposer->memberSeason->member->last_name.' '.$proposer->memberSeason->member->first_name,
                'current_unit' => $allocationSwap->proposer_snapshot['unit_code'],
                'new_unit' => $allocationSwap->recipient_snapshot['unit_code'],
                'current_price' => $allocationSwap->proposer_snapshot['amount_due'],
                'new_price' => $allocationSwap->proposer_snapshot['new_price'],
                'settled' => $proposerSettled,
                'status' => $allocationSwap->proposer_snapshot['status'],
            ],
            'recipient' => [
                'name' => $recipient->memberSeason->member->last_name.' '.$recipient->memberSeason->member->first_name,
                'current_unit' => $allocationSwap->recipient_snapshot['unit_code'],
                'new_unit' => $allocationSwap->proposer_snapshot['unit_code'],
                'current_price' => $allocationSwap->recipient_snapshot['amount_due'],
                'new_price' => $allocationSwap->recipient_snapshot['new_price'],
                'settled' => $recipientSettled,
                'status' => $allocationSwap->recipient_snapshot['status'],
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function accept(Request $request, AllocationSwapRequest $allocationSwap, AllocationService $allocations, AllocationPaymentService $payments, AllocationSwapService $swaps): JsonResponse
    {
        return DB::transaction(function () use ($request, $allocationSwap, $allocations, $payments, $swaps) {
            PaymentProcessingLock::acquire();
            $allocations->lockSeason($allocationSwap->season_id);
            $swap = AllocationSwapRequest::whereKey($allocationSwap->id)->lockForUpdate()->firstOrFail();
            $this->authorizeParticipant($request, $swap);
            abort_unless($swap->recipient_id === $request->user()->id, 403);
            abort_unless($swap->status === AllocationSwapRequest::STATUS_PENDING, 409, 'This swap request is no longer pending.');

            $ids = [$swap->proposer_allocation_id, $swap->recipient_allocation_id];
            $records = Allocation::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $proposer = $records->get($swap->proposer_allocation_id);
            $recipient = $records->get($swap->recipient_allocation_id);
            $snapshots = $proposer && $recipient ? [
                'proposer' => $swaps->snapshot($proposer, $recipient),
                'recipient' => $swaps->snapshot($recipient, $proposer),
            ] : null;
            if (! $snapshots || ! $snapshots['proposer'] || ! $snapshots['recipient']
                || $snapshots['proposer'] !== $swap->proposer_snapshot
                || $snapshots['recipient'] !== $swap->recipient_snapshot) {
                $swaps->invalidate($swap);

                return response()->json(['message' => 'The allocation, payments or price changed. This request is no longer valid.'], 409);
            }

            $proposerUnit = $proposer->unit_season_id;
            $recipientUnit = $recipient->unit_season_id;
            $payments->applyPrice($proposer, BigDecimal::of($swap->proposer_snapshot['new_price']));
            $payments->applyPrice($recipient, BigDecimal::of($swap->recipient_snapshot['new_price']));
            $proposer->unit_season_id = $recipientUnit;
            $recipient->unit_season_id = $proposerUnit;
            $proposer->save();
            $recipient->save();

            AllocationSwapRequest::where('status', AllocationSwapRequest::STATUS_PENDING)
                ->where('id', '!=', $swap->id)
                ->where(function ($query) use ($ids) {
                    $query->whereIn('proposer_allocation_id', $ids)
                        ->orWhereIn('recipient_allocation_id', $ids);
                })
                ->update(['status' => AllocationSwapRequest::STATUS_INVALIDATED, 'updated_at' => now()]);
            $swap->update(['status' => AllocationSwapRequest::STATUS_ACCEPTED]);

            return response()->json([
                'status' => $swap->status,
                'allocations' => [
                    ['id' => $proposer->id, 'status' => $proposer->status],
                    ['id' => $recipient->id, 'status' => $recipient->status],
                ],
            ]);
        });
    }

    public function reject(Request $request, AllocationSwapRequest $allocationSwap): JsonResponse
    {
        return $this->respondToRequest($request, $allocationSwap, AllocationSwapRequest::STATUS_REJECTED, false);
    }

    public function withdraw(Request $request, AllocationSwapRequest $allocationSwap): JsonResponse
    {
        return $this->respondToRequest($request, $allocationSwap, AllocationSwapRequest::STATUS_WITHDRAWN, true);
    }

    public function ownerIndex(Request $request, Season $season, AllocationSwapService $swaps): JsonResponse
    {
        $this->authorizeOwner($request, $season);
        $requests = AllocationSwapRequest::where('season_id', $season->id)
            ->where('status', AllocationSwapRequest::STATUS_PENDING)
            ->orderBy('created_at')
            ->get()
            ->filter(function (AllocationSwapRequest $swap) use ($swaps) {
                if ($swaps->isCurrent($swap)) {
                    return true;
                }
                $swaps->invalidate($swap);

                return false;
            })
            ->map(fn (AllocationSwapRequest $swap) => $swaps->present($swap) + [
                'can_remove' => $swap->created_at->lt(now()->subWeek()),
            ])
            ->values();

        return response()->json(['requests' => $requests]);
    }

    public function ownerRemove(Request $request, Season $season, AllocationSwapRequest $allocationSwap, AllocationService $allocations): JsonResponse
    {
        return DB::transaction(function () use ($request, $season, $allocationSwap, $allocations) {
            PaymentProcessingLock::acquire();
            $allocations->lockSeason($season->id);
            $lockedSeason = Season::whereKey($season->id)->lockForUpdate()->firstOrFail();
            $this->authorizeOwner($request, $lockedSeason);
            $swap = AllocationSwapRequest::whereKey($allocationSwap->id)->lockForUpdate()->firstOrFail();
            abort_unless($swap->season_id === $lockedSeason->id, 404);
            abort_unless($swap->status === AllocationSwapRequest::STATUS_PENDING, 409, 'This swap request is no longer pending.');
            abort_unless($swap->created_at->lt(now()->subWeek()), 409, 'Pending requests can be removed after one week.');
            $swap->update(['status' => AllocationSwapRequest::STATUS_OWNER_REMOVED]);

            return response()->json(['status' => $swap->status]);
        });
    }

    private function respondToRequest(Request $request, AllocationSwapRequest $allocationSwap, string $status, bool $proposerOnly): JsonResponse
    {
        return DB::transaction(function () use ($request, $allocationSwap, $status, $proposerOnly) {
            $swap = AllocationSwapRequest::whereKey($allocationSwap->id)->lockForUpdate()->firstOrFail();
            $this->authorizeParticipant($request, $swap);
            abort_unless(
                $proposerOnly
                    ? $swap->proposer_id === $request->user()->id
                    : $swap->recipient_id === $request->user()->id,
                403,
            );
            abort_unless($swap->status === AllocationSwapRequest::STATUS_PENDING, 409, 'This swap request is no longer pending.');
            $swap->update(['status' => $status]);

            return response()->json(['status' => $status]);
        });
    }

    private function authorizeParticipant(Request $request, AllocationSwapRequest $swap): void
    {
        abort_if($request->user()->is_deactivated, 403);
        abort_unless(in_array($request->user()->id, [$swap->proposer_id, $swap->recipient_id], true), 404);
    }

    private function authorizeOwner(Request $request, Season $season): void
    {
        abort_if($request->user()->is_deactivated, 403);
        abort_unless($season->owners()->whereKey($request->user()->id)->exists(), 403);
    }

    private function settledAmount(array $snapshot): string
    {
        $settled = BigDecimal::zero();
        foreach ($snapshot['settlements'] as $settlement) {
            $settled = $settled->plus($settlement['amount']);
        }

        return (string) $settled->toScale(2);
    }
}
