<?php

namespace App\Http\Requests;

use App\Enums\ProductStockPolicy;
use App\Models\Product;
use App\Support\Digits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->canManageProducts() ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var Product|null $product */
        $product = $this->route('product');

        return [
            'category_id' => ['nullable', 'integer', 'exists:product_categories,id'],
            'parent_product_id' => [
                'nullable',
                'integer',
                'exists:products,id',
                Rule::notIn([$product?->id]),
            ],
            'variant_color' => ['nullable', 'string', 'max:80'],
            'variant_size' => ['nullable', 'string', 'max:80'],
            'code' => [
                'required',
                'string',
                'max:50',
                'regex:/^[\p{L}\p{N}][\p{L}\p{N}_-]*$/u',
                Rule::unique('products', 'code')->ignore($product?->id),
                Rule::unique('products', 'barcode')->ignore($product?->id),
            ],
            'barcode' => [
                'nullable',
                'string',
                'max:64',
                'regex:/^[\p{L}\p{N}][\p{L}\p{N}_-]*$/u',
                Rule::unique('products', 'barcode')->ignore($product?->id),
                Rule::unique('products', 'code')->ignore($product?->id),
            ],
            'name' => ['required', 'string', 'max:180'],
            'item_type' => ['required', 'in:stock,non_stock,service'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:max_width=4096,max_height=4096'],
            'remove_image' => ['sometimes', 'boolean'],
            'unit' => ['nullable', 'string', 'max:30'],
            'base_unit_id' => ['nullable', 'integer', 'exists:units_of_measure,id'],
            'purchase_unit_id' => ['nullable', 'integer', 'exists:units_of_measure,id'],
            'purchase_conversion_factor' => ['nullable', 'numeric', 'gt:0', 'decimal:0,6'],
            'sales_unit_id' => ['nullable', 'integer', 'exists:units_of_measure,id'],
            'sales_conversion_factor' => ['nullable', 'numeric', 'gt:0', 'decimal:0,6'],
            'purchase_price' => ['required', 'numeric', 'min:0', 'max:9999999999999999', 'decimal:0,2'],
            'sale_price' => ['required', 'numeric', 'min:0', 'max:9999999999999999', 'decimal:0,2'],
            'tax_rate' => ['required', 'numeric', 'between:0,100', 'decimal:0,2'],
            'reorder_level' => ['required', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,3'],
            'safety_stock' => ['required', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,3'],
            'reorder_quantity' => ['required', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,3'],
            'max_stock' => ['nullable', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,3', 'gte:reorder_level'],
            'stock_policy' => ['required', Rule::enum(ProductStockPolicy::class)],
            'track_batches' => ['required', 'boolean'],
            'track_serials' => ['required', 'boolean'],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['required', 'boolean'],
            'version' => $product === null ? ['nullable', 'integer', 'min:0'] : ['required', 'integer', 'min:0'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->mergeIfMissing([
            'category_id' => null,
            'parent_product_id' => null,
            'variant_color' => null,
            'variant_size' => null,
            'safety_stock' => '0',
            'reorder_quantity' => '0',
            'max_stock' => null,
            'stock_policy' => 'simple',
            'item_type' => 'stock',
            'track_batches' => false,
            'track_serials' => false,
        ]);
        $normalized = [];

        foreach (['code', 'barcode', 'name', 'unit', 'description', 'variant_color', 'variant_size'] as $field) {
            if (! $this->has($field)) {
                continue;
            }

            $value = $this->input($field);
            $normalized[$field] = is_string($value) ? trim(Digits::toLatin($value)) : $value;

            if ($normalized[$field] === '') {
                $normalized[$field] = null;
            }
        }

        foreach (['purchase_conversion_factor', 'sales_conversion_factor', 'purchase_price', 'sale_price', 'tax_rate', 'reorder_level', 'safety_stock', 'reorder_quantity', 'max_stock'] as $field) {
            if (! $this->has($field)) {
                continue;
            }

            $value = $this->input($field);
            $normalized[$field] = is_string($value)
                ? trim(Digits::normalizeNumber($value))
                : $value;
        }

        $this->merge($normalized);
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'variant_color' => 'رنگ',
            'variant_size' => 'سایز',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'image.image' => 'لطفاً یک تصویر معتبر انتخاب کنید.',
            'image.mimes' => 'تصویر باید از نوع JPEG، PNG یا WebP باشد.',
            'image.max' => 'حجم تصویر نباید بیشتر از ۲ مگابایت باشد.',
            'image.dimensions' => 'ابعاد تصویر نباید بیشتر از ۴۰۹۶ × ۴۰۹۶ پیکسل باشد.',
            'code.regex' => 'کد کالا فقط می‌تواند شامل حروف، اعداد، خط تیره و زیرخط باشد.',
            'barcode.regex' => 'بارکد فقط می‌تواند شامل حروف، اعداد، خط تیره و زیرخط باشد.',
            'code.unique' => 'این کد کالا قبلاً به عنوان کد یا بارکد ثبت شده است.',
            'barcode.unique' => 'این بارکد قبلاً به عنوان کد یا بارکد ثبت شده است.',
            'tax_rate.between' => 'نرخ مالیات باید بین صفر تا صد باشد.',
            'base_unit_id.exists' => 'واحد پایه انتخاب‌شده معتبر نیست.',
            'purchase_unit_id.exists' => 'واحد خرید انتخاب‌شده معتبر نیست.',
            'sales_unit_id.exists' => 'واحد فروش انتخاب‌شده معتبر نیست.',
            'purchase_conversion_factor.gt' => 'ضریب تبدیل واحد خرید باید بزرگ‌تر از صفر باشد.',
            'sales_conversion_factor.gt' => 'ضریب تبدیل واحد فروش باید بزرگ‌تر از صفر باشد.',
            'purchase_conversion_factor.decimal' => 'ضریب تبدیل واحد خرید حداکثر شش رقم اعشار دارد.',
            'sales_conversion_factor.decimal' => 'ضریب تبدیل واحد فروش حداکثر شش رقم اعشار دارد.',
            'reorder_level.decimal' => 'نقطه سفارش حداکثر می‌تواند سه رقم اعشار داشته باشد.',
            'max_stock.gte' => 'حداکثر موجودی نمی‌تواند کمتر از نقطه سفارش باشد.',
            'parent_product_id.not_in' => 'کالا نمی‌تواند والد خودش باشد.',
        ];
    }
}
