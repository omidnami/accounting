<?php

namespace App\Http\Requests;

use App\Models\FiscalYear;
use App\Models\Store;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TreasuryAllocationRequest extends FormRequest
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
            'direction' => ['required', Rule::in(['customer', 'supplier'])],
            'party_id' => ['required', 'integer', 'exists:parties,id'],
            'allocation_date' => [
                'required',
                'date',
                ...($fiscalYear ? [
                    'after_or_equal:'.$fiscalYear->starts_on->toDateString(),
                    'before_or_equal:'.$fiscalYear->ends_on->toDateString(),
                ] : []),
            ],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.source_id' => ['required', 'integer'],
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
            'lines.required' => 'حداقل یک ردیف تخصیص لازم است.',
            'lines.min' => 'حداقل یک ردیف تخصیص لازم است.',
            'lines.*.amount.gt' => 'مبلغ تخصیص باید بزرگ‌تر از صفر باشد.',
        ];
    }
}
