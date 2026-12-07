<?php

namespace App\Http\Requests;

use App\Models\FiscalYear;
use App\Models\Store;
use Illuminate\Foundation\Http\FormRequest;

class TreasuryTransferRequest extends FormRequest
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
            'transfer_date' => [
                'required',
                'date',
                ...($fiscalYear ? [
                    'after_or_equal:'.$fiscalYear->starts_on->toDateString(),
                    'before_or_equal:'.$fiscalYear->ends_on->toDateString(),
                ] : []),
            ],
            'source_treasury_account_id' => [
                'required',
                'integer',
                'exists:treasury_accounts,id',
                'different:destination_treasury_account_id',
            ],
            'destination_treasury_account_id' => [
                'required',
                'integer',
                'exists:treasury_accounts,id',
            ],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'reference' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'source_treasury_account_id.different' => 'حساب مبدأ و مقصد انتقال نباید یکسان باشند.',
            'amount.gt' => 'مبلغ انتقال باید بزرگ‌تر از صفر باشد.',
            'amount.decimal' => 'مبلغ انتقال حداکثر دو رقم اعشار دارد.',
        ];
    }
}
