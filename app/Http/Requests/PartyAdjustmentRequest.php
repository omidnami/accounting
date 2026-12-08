<?php

namespace App\Http\Requests;

use App\Enums\PartyAdjustmentEffect;
use App\Models\FiscalYear;
use App\Models\Store;
use App\Support\Digits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PartyAdjustmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->canManageParties() ?? false;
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
            'adjustment_date' => [
                'required',
                'date',
                ...($fiscalYear ? [
                    'after_or_equal:'.$fiscalYear->starts_on->toDateString(),
                    'before_or_equal:'.$fiscalYear->ends_on->toDateString(),
                ] : []),
            ],
            'party_id' => ['required', 'integer', 'exists:parties,id'],
            'effect' => ['required', Rule::enum(PartyAdjustmentEffect::class)],
            'gl_account_id' => ['required', 'integer', 'exists:accounts,id'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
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
            'effect.required' => 'نوع تعدیل را انتخاب کنید.',
            'party_id.required' => 'طرف‌حساب تعدیل را انتخاب کنید.',
            'gl_account_id.required' => 'حساب تعدیل را انتخاب کنید.',
            'amount.gt' => 'مبلغ تعدیل باید بزرگ‌تر از صفر باشد.',
            'reason.required' => 'دلیل تعدیل الزامی است.',
        ];
    }
}
