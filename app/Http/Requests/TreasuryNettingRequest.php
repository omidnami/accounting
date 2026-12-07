<?php

namespace App\Http\Requests;

use App\Models\FiscalYear;
use App\Models\Store;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TreasuryNettingRequest extends FormRequest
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
        $storeId = Store::query()->where('code', 'MAIN')->value('id');
        $fiscalYear = FiscalYear::query()
            ->where('store_id', $storeId)
            ->where('is_current', true)
            ->first();

        return [
            'submission_token' => ['required', 'uuid'],
            'party_id' => ['required', 'integer', 'exists:parties,id'],
            'netting_date' => [
                'required',
                'date',
                ...($fiscalYear ? [
                    'after_or_equal:'.$fiscalYear->starts_on->toDateString(),
                    'before_or_equal:'.$fiscalYear->ends_on->toDateString(),
                ] : []),
            ],
            'lines' => ['required', 'array', 'min:2', 'max:100'],
            'lines.*.side' => ['required', Rule::in(['receivable', 'payable'])],
            'lines.*.invoice_id' => ['required', 'integer', 'exists:invoices,id'],
            'lines.*.amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'lines.min' => 'تهاتر باید حداقل یک ردیف دریافتنی و یک ردیف پرداختنی داشته باشد.',
            'lines.*.amount.gt' => 'مبلغ تهاتر باید بزرگ‌تر از صفر باشد.',
        ];
    }
}
