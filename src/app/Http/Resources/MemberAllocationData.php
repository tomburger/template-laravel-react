<?php

namespace App\Http\Resources;

use App\Models\Allocation;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

class MemberAllocationData
{
    public static function fromAllocation(Allocation $allocation): array
    {
        $location = $allocation->unitSeason->unit->location;
        $settled = BigDecimal::zero();
        foreach (DB::table('settlements')->where('allocation_id', $allocation->id)->pluck('amount') as $amount) {
            $settled = $settled->plus((string) $amount);
        }
        $outstanding = BigDecimal::max(BigDecimal::zero(), BigDecimal::of($allocation->amount_due)->minus($settled));

        return [
            'id' => $allocation->id,
            'season_name' => $allocation->memberSeason->season->name,
            'season_status' => $allocation->memberSeason->season->status,
            'location_name' => $location->name,
            'payment_iban' => $location->payment_iban,
            'payment_account' => $location->payment_account,
            'payment_bank_code' => $location->payment_bank_code,
            'unit_code' => $allocation->unitSeason->unit->code,
            'status' => $allocation->status,
            'amount_due' => $allocation->amount_due,
            'outstanding' => (string) $outstanding->toScale(2),
            'variable_symbol' => $allocation->variable_symbol,
        ];
    }
}
