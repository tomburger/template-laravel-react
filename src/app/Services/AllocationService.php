<?php

namespace App\Services;

use App\Models\Allocation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AllocationService
{
    public function lockSeason(int $seasonId): void
    {
        // A write acquires the season lock on SQLite as well as databases with row locks.
        DB::table('seasons')->where('id', $seasonId)->update(['id' => $seasonId]);
    }

    public function nextVariableSymbol(): string
    {
        $highest = Allocation::pluck('variable_symbol')->map(fn ($value) => (int) $value)->max() ?? 0;
        $symbol = (string) max($highest + 1, 1000000001);

        if (strlen($symbol) > 10) {
            throw ValidationException::withMessages(['variable_symbol' => 'No variable symbols are available.']);
        }

        return $symbol;
    }
}
