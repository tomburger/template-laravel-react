<?php

namespace App\Services;

use App\Models\Allocation;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ExamplePaymentCsvService
{
    public function generate(): string
    {
        $allocations = collect();
        foreach ([Allocation::STATUS_PAID, Allocation::STATUS_CANCELLED, null] as $status) {
            $query = Allocation::query()->where('amount_due', '>=', '0.02')->inRandomOrder();
            if ($status !== null) {
                $query->where('status', $status);
            }

            foreach ($query->cursor() as $allocation) {
                if (! preg_match('/^[0-9]{1,10}$/D', $allocation->variable_symbol)
                    || $allocations->contains('id', $allocation->id)) {
                    continue;
                }
                $allocations->push($allocation);
                if ($status !== null || $allocations->count() === 10) {
                    break;
                }
            }
        }

        abort_if($allocations->isEmpty(), 422, 'No allocations have a numeric variable symbol and an amount of at least 0.02.');

        $stream = fopen('php://temp', 'w+');
        if ($stream === false) {
            throw new RuntimeException('Unable to create the example CSV.');
        }

        try {
            $this->writeRow($stream, ['ID pohybu', 'Datum', 'Objem', 'Měna', 'VS', 'Uživatelská identifikace', 'Zpráva pro příjemce', 'Typ']);
            $scenarios = ['full', 'partial', 'overpaid'];
            shuffle($scenarios);
            $ids = [];

            foreach ($allocations as $index => $allocation) {
                $amount = BigDecimal::of($allocation->amount_due);
                $scenario = $scenarios[$index % count($scenarios)];
                if ($scenario === 'partial') {
                    $amount = BigDecimal::max(
                        $amount->multipliedBy(random_int(25, 75))->dividedBy(100, 2, RoundingMode::DOWN),
                        BigDecimal::of('0.01')
                    );
                } elseif ($scenario === 'overpaid') {
                    $amount = $amount->plus($amount->multipliedBy(random_int(10, 50))->dividedBy(100, 2, RoundingMode::DOWN))->plus('0.01');
                }

                $id = null;
                for ($attempt = 0; $attempt < 10; $attempt++) {
                    $candidate = (string) random_int(999000000000, 999999999999);
                    if (! in_array($candidate, $ids, true) && ! DB::table('payments')->where('external_id', $candidate)->exists()) {
                        $id = $candidate;
                        $ids[] = $id;
                        break;
                    }
                }
                if ($id === null) {
                    throw new RuntimeException('Unable to generate an unused example transaction ID.');
                }

                $this->writeRow($stream, [
                    $id, now()->subDays(random_int(0, 30))->format('d.m.Y'),
                    str_replace('.', ',', (string) $amount->toScale(2)), 'CZK', $allocation->variable_symbol,
                    'SAMPLE ONLY', "SAMPLE ONLY - {$scenario}, allocation {$allocation->status}", 'Example payment',
                ]);
            }

            rewind($stream);
            $csv = stream_get_contents($stream);
            if ($csv === false) {
                throw new RuntimeException('Unable to read the example CSV.');
            }

            return $csv;
        } finally {
            fclose($stream);
        }
    }

    private function writeRow($stream, array $row): void
    {
        if (fputcsv($stream, $row, ';', '"', '') === false) {
            throw new RuntimeException('Unable to write the example CSV.');
        }
    }
}
