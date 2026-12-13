<?php

namespace App\Http\Requests;

use App\Models\Season;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSeasonRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'variable_symbol_code' => ['nullable', 'string', 'regex:/^[0-9]{2}$/D', Rule::unique('seasons', 'variable_symbol_code')->ignore($this->route('season'))],
            'start_date' => 'required|date_format:Y-m-d',
            'end_date' => 'required|date_format:Y-m-d|after_or_equal:start_date',
            'status' => ['sometimes', 'required', 'string', Rule::in(Season::STATUSES)],
            'allocation_expiry_days' => 'nullable|integer|min:1|max:3650',
            // Scribe inspects rules without an authenticated user.
            'owner_ids' => ($this->user()?->isContentManager() ?? true) ? 'required|array|min:1' : 'prohibited',
            'owner_ids.*' => 'required|integer|distinct|exists:users,id',
        ];
    }
}
