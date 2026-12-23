<?php

namespace App\Services;

use App\Models\Allocation;
use App\Models\AllocationSwapRequest;
use App\Models\Season;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

class AllocationSwapService
{
    public function __construct(private PricingService $pricing)
    {
    }

    public function snapshot(Allocation $allocation, Allocation $other): ?array
    {
        $allocation->loadMissing(['memberSeason.member.user', 'unitSeason.unit.location', 'unitSeason.season']);
        $other->loadMissing(['memberSeason.member.user', 'unitSeason.unit.location', 'unitSeason.season']);
        $season = $allocation->unitSeason->season;
        if ($allocation->status === Allocation::STATUS_CANCELLED
            || $other->status === Allocation::STATUS_CANCELLED
            || $allocation->memberSeason->season_id !== $season->id
            || $other->memberSeason->season_id !== $season->id
            || $other->unitSeason->season_id !== $season->id
            || $allocation->unitSeason->unit->location_id !== $other->unitSeason->unit->location_id
            || $allocation->unit_season_id === $other->unit_season_id
            || $allocation->memberSeason->member_id === $other->memberSeason->member_id
            || $allocation->memberSeason->member->user->is_deactivated
            || $other->memberSeason->member->user->is_deactivated
            || ! in_array($season->status, [Season::STATUS_OPEN, Season::STATUS_RESERVED], true)
            || Allocation::where('unit_season_id', $allocation->unit_season_id)->where('status', '!=', Allocation::STATUS_CANCELLED)->count() !== 1
            || Allocation::where('unit_season_id', $other->unit_season_id)->where('status', '!=', Allocation::STATUS_CANCELLED)->count() !== 1) {
            return null;
        }

        $rule = $this->pricing->resolve($season->id, $other->unitSeason->category, $allocation->memberSeason->category);
        if (! $rule) {
            return null;
        }
        $settlements = DB::table('settlements')
            ->join('payments', 'payments.id', '=', 'settlements.payment_id')
            ->where('settlements.allocation_id', $allocation->id)
            ->orderBy('settlements.id')
            ->get([
                'settlements.id', 'settlements.payment_id', 'settlements.amount',
                'payments.external_id', 'payments.amount as payment_amount', 'payments.paid_at', 'payments.source',
            ])
            ->map(fn ($settlement) => [
                'id' => $settlement->id,
                'payment_id' => $settlement->payment_id,
                'amount' => (string) BigDecimal::of((string) $settlement->amount)->toScale(2),
                'external_id' => $settlement->external_id,
                'payment_amount' => (string) BigDecimal::of((string) $settlement->payment_amount)->toScale(2),
                'paid_at' => $settlement->paid_at,
                'source' => $settlement->source,
            ])->all();

        return [
            'allocation_id' => $allocation->id,
            'member_id' => $allocation->memberSeason->member_id,
            'unit_season_id' => $allocation->unit_season_id,
            'unit_code' => $allocation->unitSeason->unit->code,
            'season_id' => $season->id,
            'amount_due' => $allocation->amount_due,
            'status' => $allocation->status,
            'variable_symbol' => $allocation->variable_symbol,
            'member_category' => $allocation->memberSeason->category,
            'unit_category' => $allocation->unitSeason->category,
            'new_price' => $rule->price,
            'settlements' => $settlements,
        ];
    }

    public function fingerprint(array $snapshot): string
    {
        return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{proposer: array, recipient: array}|null
     */
    public function currentSnapshots(AllocationSwapRequest $request): ?array
    {
        if (! $request->proposer_allocation_id || ! $request->recipient_allocation_id) {
            return null;
        }
        $allocations = Allocation::whereIn('id', [
            $request->proposer_allocation_id,
            $request->recipient_allocation_id,
        ])->get()->keyBy('id');
        $proposer = $allocations->get($request->proposer_allocation_id);
        $recipient = $allocations->get($request->recipient_allocation_id);
        if (! $proposer || ! $recipient) {
            return null;
        }

        $proposerSnapshot = $this->snapshot($proposer, $recipient);
        $recipientSnapshot = $this->snapshot($recipient, $proposer);
        if (! $proposerSnapshot || ! $recipientSnapshot) {
            return null;
        }

        return ['proposer' => $proposerSnapshot, 'recipient' => $recipientSnapshot];
    }

    public function isCurrent(AllocationSwapRequest $request): bool
    {
        $snapshots = $this->currentSnapshots($request);

        return $snapshots !== null
            && $snapshots['proposer'] === $request->proposer_snapshot
            && $snapshots['recipient'] === $request->recipient_snapshot;
    }

    public function invalidate(AllocationSwapRequest $request): void
    {
        AllocationSwapRequest::whereKey($request->id)
            ->where('status', AllocationSwapRequest::STATUS_PENDING)
            ->update(['status' => AllocationSwapRequest::STATUS_INVALIDATED, 'updated_at' => now()]);
    }

    /**
     * @return array<string, mixed>
     */
    public function present(AllocationSwapRequest $request): array
    {
        $request->loadMissing([
            'season:id,name',
            'proposer:id,name',
            'recipient:id,name',
            'proposerAllocation.memberSeason.member',
            'proposerAllocation.unitSeason.unit',
            'recipientAllocation.memberSeason.member',
            'recipientAllocation.unitSeason.unit',
        ]);
        $proposerAllocation = $request->proposerAllocation;
        $recipientAllocation = $request->recipientAllocation;

        return [
            'id' => $request->id,
            'season_id' => $request->season_id,
            'season_name' => $request->season->name,
            'proposer_name' => $proposerAllocation
                ? $proposerAllocation->memberSeason->member->last_name.' '.$proposerAllocation->memberSeason->member->first_name
                : $request->proposer->name,
            'recipient_name' => $recipientAllocation
                ? $recipientAllocation->memberSeason->member->last_name.' '.$recipientAllocation->memberSeason->member->first_name
                : $request->recipient->name,
            'proposer_unit' => $request->proposer_snapshot['unit_code'],
            'recipient_unit' => $request->recipient_snapshot['unit_code'],
            'proposer_price' => $request->proposer_snapshot['new_price'],
            'recipient_price' => $request->recipient_snapshot['new_price'],
            'created_at' => $request->created_at->toISOString(),
            'removable_at' => $request->created_at->copy()->addWeek()->toISOString(),
        ];
    }
}
