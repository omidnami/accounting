<?php

namespace App\Http\Requests;

use App\Enums\TreasurySettlementType;
use App\Enums\TreasuryVoucherKind;
use App\Models\FiscalYear;
use App\Models\Store;
use App\Support\Digits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TreasuryVoucherRequest extends FormRequest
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
            'voucher_date' => [
                'required',
                'date',
                ...($fiscalYear ? [
                    'after_or_equal:'.$fiscalYear->starts_on->toDateString(),
                    'before_or_equal:'.$fiscalYear->ends_on->toDateString(),
                ] : []),
            ],
            'kind' => ['required', Rule::enum(TreasuryVoucherKind::class)],
            'settlement_type' => ['required', Rule::enum(TreasurySettlementType::class)],
            'treasury_account_id' => ['nullable', 'integer', 'exists:treasury_accounts,id'],
            'party_id' => ['nullable', 'integer', 'exists:parties,id'],
            'reference' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.account_id' => ['required', 'integer', 'exists:accounts,id'],
            'lines.*.amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'lines.*.tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
            'lines.*.description' => ['nullable', 'string', 'max:500'],
            'lines.*.cost_center_id' => ['nullable', 'integer', 'exists:dimension_values,id'],
            'lines.*.profit_center_id' => ['nullable', 'integer', 'exists:dimension_values,id'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $lines = $this->input('lines');

        if (is_array($lines)) {
            $lines = array_map(function (mixed $line): mixed {
                if (! is_array($line)) {
                    return $line;
                }

                foreach (['amount', 'tax_rate'] as $field) {
                    if (isset($line[$field]) && is_string($line[$field])) {
                        $line[$field] = trim(Digits::normalizeNumber($line[$field]));
                    }
                }

                return $line;
            }, $lines);
        }

        $this->merge(['lines' => $lines]);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'kind.required' => 'نوع سند را انتخاب کنید.',
            'settlement_type.required' => 'روش تسویه را انتخاب کنید.',
            'lines.required' => 'حداقل یک ردیف برای سند لازم است.',
            'lines.min' => 'حداقل یک ردیف برای سند لازم است.',
            'lines.*.account_id.required' => 'حساب هر ردیف را انتخاب کنید.',
            'lines.*.amount.gt' => 'مبلغ هر ردیف باید بزرگ‌تر از صفر باشد.',
            'lines.*.amount.decimal' => 'مبلغ هر ردیف حداکثر دو رقم اعشار دارد.',
            'lines.*.tax_rate.max' => 'نرخ مالیات نمی‌تواند بیشتر از صد درصد باشد.',
        ];
    }
}
