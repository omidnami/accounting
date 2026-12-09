<?php

namespace App\Http\Requests;

use App\Models\DimensionType;
use App\Models\DimensionValue;
use App\Models\FiscalYear;
use App\Models\Party;
use App\Models\Store;
use App\Support\Digits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SalesInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->canManageSales() ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $store = Store::query()->where('code', 'MAIN')->first();
        $storeId = $store?->id;
        $baseCurrencyId = $store?->base_currency_id;
        $fiscalYear = FiscalYear::query()
            ->where('store_id', $storeId)
            ->where('is_current', true)
            ->first();

        return [
            'submission_token' => ['required', 'uuid'],
            'customer_id' => [
                'required',
                'integer',
                Rule::exists('customers', 'id')->where(function ($query) use ($storeId): void {
                    $query->whereIn(
                        'party_id',
                        Party::query()
                            ->select('id')
                            ->where('store_id', $storeId)
                            ->where('is_active', true),
                    );
                }),
            ],
            'invoice_date' => [
                'required',
                'date',
                ...($fiscalYear ? [
                    'after_or_equal:'.$fiscalYear->starts_on->toDateString(),
                    'before_or_equal:'.$fiscalYear->ends_on->toDateString(),
                ] : []),
            ],
            'due_date' => ['nullable', 'date', 'after_or_equal:invoice_date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id'],
            'cost_center_id' => [
                'nullable',
                'integer',
                Rule::exists('dimension_values', 'id')->where('store_id', $storeId),
            ],
            'profit_center_id' => [
                'nullable',
                'integer',
                Rule::exists('dimension_values', 'id')->where('store_id', $storeId),
            ],
            'currency_id' => [
                'nullable',
                'integer',
                Rule::exists('currencies', 'id')->where('is_active', true),
            ],
            'exchange_rate' => [
                Rule::requiredIf(fn (): bool => $this->filled('currency_id')
                    && (int) $this->input('currency_id') !== (int) $baseCurrencyId),
                'nullable',
                'numeric',
                'gt:0',
            ],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'items.*.unit_of_measure_id' => ['nullable', 'integer', 'exists:units_of_measure,id'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'items.*.unit_price' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'items.*.discount_amount' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'items.*.tax_rate' => ['nullable', 'numeric', 'between:0,100', 'decimal:0,2'],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $storeId = Store::query()->where('code', 'MAIN')->value('id');

            foreach ([
                'cost_center_id' => 'cost_center',
                'profit_center_id' => 'profit_center',
            ] as $field => $typeCode) {
                $valueId = $this->input($field);

                if ($valueId === null || $valueId === '') {
                    continue;
                }

                $type = DimensionType::query()
                    ->where('code', $typeCode)
                    ->where('is_active', true)
                    ->where(function ($query) use ($storeId): void {
                        $query->whereNull('store_id')
                            ->orWhere('store_id', $storeId);
                    })
                    ->orderByRaw('store_id IS NULL ASC')
                    ->first();

                $valid = $type !== null && DimensionValue::query()
                    ->whereKey((int) $valueId)
                    ->where('dimension_type_id', $type->id)
                    ->where('store_id', $storeId)
                    ->where('is_active', true)
                    ->exists();

                if (! $valid) {
                    $validator->errors()->add($field, 'مقدار تفصیلی انتخاب‌شده از نوع صحیح نیست.');
                }
            }
        }];
    }

    protected function prepareForValidation(): void
    {
        $items = $this->input('items');

        if (is_array($items)) {
            $items = array_map(function (mixed $item): mixed {
                if (! is_array($item)) {
                    return $item;
                }

                foreach (['product_id', 'quantity', 'unit_price', 'discount_amount', 'tax_rate'] as $field) {
                    if (isset($item[$field]) && is_string($item[$field])) {
                        $item[$field] = trim(Digits::normalizeNumber($item[$field]));
                    }
                }

                return $item;
            }, $items);
        }

        $this->merge([
            'currency_id' => $this->input('currency_id') ?: null,
            'customer_id' => is_string($this->input('customer_id'))
                ? Digits::toLatin($this->input('customer_id'))
                : $this->input('customer_id'),
            'items' => $items,
        ]);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'customer_id.required' => 'مشتری فاکتور را انتخاب کنید.',
            'items.required' => 'فاکتور باید حداقل یک قلم داشته باشد.',
            'items.min' => 'فاکتور باید حداقل یک قلم داشته باشد.',
            'items.*.product_id.distinct' => 'هر کالا فقط یک بار می‌تواند در فاکتور باشد.',
            'items.*.quantity.gt' => 'مقدار هر قلم باید بزرگ‌تر از صفر باشد.',
            'items.*.unit_price.gt' => 'قیمت هر قلم باید بزرگ‌تر از صفر باشد.',
            'currency_id.exists' => 'ارز انتخاب‌شده معتبر یا فعال نیست.',
            'exchange_rate.required' => 'برای ارز خارجی، نرخ تسعیر را وارد کنید.',
            'exchange_rate.gt' => 'نرخ تسعیر باید بزرگ‌تر از صفر باشد.',
            'items.*.tax_rate.between' => 'نرخ مالیات باید بین صفر تا صد باشد.',
        ];
    }
}
