<?php

namespace App\Services;

use App\Models\Allocation;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

class PaymentSettlementService
{
    public function settle(): array
    {
        return DB::transaction(function () {
            PaymentProcessingLock::acquire();

            $payments = DB::table('payments')->orderBy('id')->lockForUpdate()->get();
            $allocations = Allocation::orderBy('id')->lockForUpdate()->get();
            $bySymbol = [];
            foreach ($allocations as $allocation) {
                $symbol = $this->normalizeSymbol($allocation->variable_symbol);
                if ($symbol !== null) {
                    $bySymbol[$symbol][] = $allocation;
                }
            }

            $paymentTotals = [];
            $allocationTotals = [];
            $pairs = [];
            foreach (DB::table('settlements')->orderBy('id')->get() as $settlement) {
                $amount = BigDecimal::of((string) $settlement->amount);
                $paymentTotals[$settlement->payment_id] = ($paymentTotals[$settlement->payment_id] ?? BigDecimal::zero())->plus($amount);
                $allocationTotals[$settlement->allocation_id] = ($allocationTotals[$settlement->allocation_id] ?? BigDecimal::zero())->plus($amount);
                $pairs[$settlement->payment_id][$settlement->allocation_id] = $settlement;
            }

            $result = [
                'settled' => 0, 'confirmed' => 0, 'unmatched' => 0, 'ambiguous' => 0,
                'cancelled' => 0, 'ineligible' => 0, 'fully_used' => 0,
                'fully_covered' => 0, 'remaining' => 0,
            ];
            foreach ($payments as $payment) {
                $amount = BigDecimal::of((string) $payment->amount);
                if ($payment->currency !== 'CZK' || $amount->isLessThanOrEqualTo(BigDecimal::zero())) {
                    $result['ineligible']++;
                    continue;
                }

                $available = $amount->minus($paymentTotals[$payment->id] ?? BigDecimal::zero());
                if ($available->isLessThanOrEqualTo(BigDecimal::zero())) {
                    $result['fully_used']++;
                    continue;
                }

                $symbol = $this->normalizeSymbol($payment->variable_symbol);
                $matches = $symbol === null ? [] : ($bySymbol[$symbol] ?? []);
                if (count($matches) === 0) {
                    $result['unmatched']++;
                    continue;
                }
                if (count($matches) !== 1) {
                    $result['ambiguous']++;
                    continue;
                }
                $allocation = $matches[0];
                if ($allocation->status === Allocation::STATUS_CANCELLED) {
                    $result['cancelled']++;
                    continue;
                }

                $allocated = $allocationTotals[$allocation->id] ?? BigDecimal::zero();
                $outstanding = BigDecimal::of($allocation->amount_due)->minus($allocated);
                if ($outstanding->isLessThanOrEqualTo(BigDecimal::zero())) {
                    $result['fully_covered']++;
                    continue;
                }
                $usable = $available->toScale(2, RoundingMode::DOWN);
                $applied = BigDecimal::min($usable, $outstanding);
                if ($applied->isLessThanOrEqualTo(BigDecimal::zero())) {
                    $result['remaining']++;
                    continue;
                }

                $existing = $pairs[$payment->id][$allocation->id] ?? null;
                if ($existing) {
                    DB::table('settlements')->where('id', $existing->id)->update([
                        'amount' => (string) BigDecimal::of((string) $existing->amount)->plus($applied),
                        'updated_at' => now(),
                    ]);
                } else {
                    DB::table('settlements')->insert([
                        'payment_id' => $payment->id,
                        'allocation_id' => $allocation->id,
                        'amount' => (string) $applied,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
                $allocationTotals[$allocation->id] = $allocated->plus($applied);
                $result['settled']++;
                if ($available->isGreaterThan($applied)) {
                    $result['remaining']++;
                }
                if ($allocation->status === Allocation::STATUS_PENDING
                    && $allocationTotals[$allocation->id]->isGreaterThanOrEqualTo(BigDecimal::of($allocation->amount_due))) {
                    $allocation->update(['status' => Allocation::STATUS_CONFIRMED]);
                    $result['confirmed']++;
                }
            }

            foreach ($payments->pluck('id')->chunk(500) as $ids) {
                DB::table('payments')->whereIn('id', $ids)
                    ->where('source', 'bank')->whereNull('settlement_checked_at')
                    ->update(['settlement_checked_at' => now()]);
            }

            return $result;
        });
    }

    private function normalizeSymbol(?string $symbol): ?string
    {
        if ($symbol === null || ! preg_match('/^[0-9]{1,10}$/D', $symbol)) {
            return null;
        }

        return ltrim($symbol, '0') ?: '0';
    }
}
