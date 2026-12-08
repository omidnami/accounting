<?php

namespace App\Http\Requests;

use App\Models\Warehouse;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class WarehouseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->canManageWarehouses() ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var Warehouse|null $warehouse */
        $warehouse = $this->route('warehouse');
        $branchId = $warehouse?->branch_id;

        return [
            'code' => [
                'required',
                'string',
                'max:30',
                'regex:/^[\p{L}\p{N}][\p{L}\p{N}_-]*$/u',
                Rule::unique('warehouses', 'code')
                    ->where(fn ($query) => $query->where('branch_id', $branchId))
                    ->ignore($warehouse?->id),
            ],
            'name' => ['required', 'string', 'max:150'],
            'location' => ['nullable', 'string', 'max:255'],
            'is_default' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code.regex' => 'کد انبار فقط می‌تواند شامل حروف، اعداد، خط تیره و زیرخط باشد.',
            'code.required' => 'کد انبار را وارد کنید.',
            'name.required' => 'نام انبار را وارد کنید.',
        ];
    }
}
