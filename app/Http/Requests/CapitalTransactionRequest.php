<?php

namespace App\Http\Requests;

use App\Enums\CapitalSettlementType;
use App\Enums\CapitalTransactionKind;
use App\Models\FiscalYear;
use App\Models\Store;
use App\Support\Digits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CapitalTransactionRequest extends FormRequest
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
            'transaction_date' => [
                'required',
                'date',
                ...($fiscalYear ? [
                    'after_or_equal:'.$fiscalYear->starts_on->toDateString(),
                    'before_or_equal:'.$fiscalYear->ends_on->toDateString(),
                ] : []),
            ],
            'kind' => ['required', Rule::enum(CapitalTransactionKind::class)],
            'settlement_type' => ['required', Rule::enum(CapitalSettlementType::class)],
            'treasury_account_id' => ['nullable', 'integer', 'exists:treasury_accounts,id'],
            'asset_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'party_id' => ['nullable', 'integer', 'exists:parties,id'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'reference' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('amount'))) {
            $this->merge([
                'amount' => trim(Digits::normalizeNumber($this->input('amount'))),
            ]);
        }
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'kind.required' => 'نوع تراکنش سرمایه را انتخاب کنید.',
            'settlement_type.required' => 'روش تسویه را انتخاب کنید.',
            'amount.gt' => 'مبلغ تراکنش سرمایه باید بزرگ‌تر از صفر باشد.',
            'amount.decimal' => 'مبلغ تراکنش حداکثر دو رقم اعشار دارد.',
        ];
    }
}
