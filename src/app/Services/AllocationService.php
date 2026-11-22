<?php

namespace App\Services;

use App\Models\Allocation;
use App\Models\Location;
use App\Models\Season;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AllocationService
{
    public function lockSeason(int $seasonId): void
    {
        // A write acquires the season lock on SQLite as well as databases with row locks.
        DB::table('seasons')->where('id', $seasonId)->update(['id' => $seasonId]);
    }

    public function nextVariableSymbol(Season $season, Location $location): string
    {
        if ($season->variable_symbol_code === null || $location->variable_symbol_code === null) {
            throw ValidationException::withMessages(['variable_symbol' => 'A season or location variable symbol code is missing. Please ask a manager to set it before creating allocations.']);
        }

        $prefix = '1'.$season->variable_symbol_code.$location->variable_symbol_code;
        DB::table('variable_symbol_sequences')->insertOrIgnore(['prefix' => $prefix, 'last_sequence' => 0]);
        $sequence = DB::table('variable_symbol_sequences')->where('prefix', $prefix)->lockForUpdate()->first();
        $number = $sequence->last_sequence;
        do {
            $number++;
            if ($number > 99999) {
                throw ValidationException::withMessages(['variable_symbol' => 'No variable symbols are available for this season and location.']);
            }
            $symbol = $prefix.str_pad((string) $number, 5, '0', STR_PAD_LEFT);
        } while (Allocation::where('variable_symbol', $symbol)->exists());

        DB::table('variable_symbol_sequences')->where('prefix', $prefix)->update(['last_sequence' => $number]);

        return $symbol;
    }
}
