<?php

namespace App\Http\Requests;

use App\Models\Store;
use Illuminate\Validation\Rule;

class UpdateQuotationRequest extends UpdateSalesInvoiceRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = parent::rules();
        $storeId = Store::query()->where('code', 'MAIN')->value('id');
        $rules['warehouse_id'] = [
            'required',
            'integer',
            Rule::exists('warehouses', 'id')->where(function ($query) use ($storeId): void {
                $query->where('store_id', $storeId)->where('is_active', true);
            }),
        ];

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'warehouse_id.required' => 'برای پیش‌فاکتور، انبار رزرو را انتخاب کنید.',
        ];
    }
}
