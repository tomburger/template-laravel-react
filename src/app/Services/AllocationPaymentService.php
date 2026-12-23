<?php

namespace App\Services;

use App\Models\Allocation;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

class AllocationPaymentService
{
    public function settled(int $allocationId): BigDecimal
    {
        $total = BigDecimal::zero();
        foreach (DB::table('settlements')->where('allocation_id', $allocationId)->pluck('amount') as $amount) {
            $total = $total->plus((string) $amount);
        }

        return $total;
    }

    public function applyPrice(Allocation $allocation, BigDecimal $price): void
    {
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
            'amount_due' => (string) $price->toScale(2),
            'status' => $status,
            'expiry_started_at' => $status === Allocation::STATUS_PENDING ? now() : $allocation->expiry_started_at,
        ]);
    }
}
