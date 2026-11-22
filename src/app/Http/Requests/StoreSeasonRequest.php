<?php

namespace App\Http\Requests;

class StoreSeasonRequest extends UpdateSeasonRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'variable_symbol_code' => ['required', 'string', 'regex:/^[0-9]{2}$/D', \Illuminate\Validation\Rule::unique('seasons', 'variable_symbol_code')],
            'copy_from_season_id' => 'nullable|integer|exists:seasons,id',
        ];
    }
}
