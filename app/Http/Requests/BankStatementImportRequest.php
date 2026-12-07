<?php

namespace App\Http\Requests;

use App\Support\Digits;
use Illuminate\Foundation\Http\FormRequest;

class BankStatementImportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->canManageTreasury() ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'treasury_account_id' => ['required', 'integer', 'exists:treasury_accounts,id'],
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:4096'],
            'opening_balance' => ['nullable', 'numeric', 'decimal:0,2'],
            'closing_balance' => ['nullable', 'numeric', 'decimal:0,2'],
        ];
    }

    protected function prepareForValidation(): void
    {
        foreach (['opening_balance', 'closing_balance'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([
                    $field => trim(Digits::normalizeNumber($this->input($field))),
                ]);
            }
        }
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.required' => 'فایل صورتحساب بانکی را انتخاب کنید.',
            'file.mimes' => 'فایل صورتحساب باید CSV یا TXT باشد.',
            'treasury_account_id.required' => 'حساب بانکی را انتخاب کنید.',
        ];
    }
}
