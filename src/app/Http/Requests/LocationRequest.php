<?php

namespace App\Http\Requests;

use App\Services\CzechBankAccount;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class LocationRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        foreach (['payment_account', 'payment_bank_code'] as $field) {
            if (is_string($this->input($field))) {
                $value = trim($this->input($field));
                $this->merge([$field => $value === '' ? null : $value]);
            }
        }
    }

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
            'variable_symbol_code' => [$this->isMethod('post') ? 'required' : 'nullable', 'string', 'regex:/^[0-9]{2}$/D', Rule::unique('locations', 'variable_symbol_code')->ignore($this->route('location'))],
            'payment_iban' => 'nullable|string|max:34',
            'payment_account' => ['bail', 'present_with:payment_bank_code', 'required_with:payment_bank_code', 'nullable', 'string', function (string $attribute, string $value, Closure $fail) {
                if (!CzechBankAccount::isValid($value)) {
                    $fail('The payment account number must be valid.');
                }
            }],
            'payment_bank_code' => ['bail', 'present_with:payment_account', 'required_with:payment_account', 'nullable', 'string', 'regex:/^[0-9]{4}$/', 'not_in:0000'],
            // Scribe inspects rules without an authenticated user.
            'owner_ids' => ($this->user()?->isContentManager() ?? true) ? 'required|array|min:1' : 'prohibited',
            'owner_ids.*' => 'required|integer|distinct|exists:users,id',
        ];
    }
}
