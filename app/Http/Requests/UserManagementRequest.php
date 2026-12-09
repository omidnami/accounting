<?php

namespace App\Http\Requests;

use App\Enums\UserRole;
use App\Models\Store;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;

class UserManagementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->canManageUsers() ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $target = $this->route('user');
        $passwordRule = Password::defaults();
        $storeId = Store::query()->where('code', 'MAIN')->value('id');

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'lowercase',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($target),
            ],
            'role' => ['required', Rule::enum(UserRole::class)],
            'branch_id' => [
                'nullable',
                'integer',
                Rule::exists('branches', 'id')->where(function ($query) use ($storeId): void {
                    $query->where('store_id', $storeId)
                        ->where('is_active', true)
                        ->where('lifecycle_status', 'active');
                }),
            ],
            'allowed_branch_ids' => ['nullable', 'array', 'max:100'],
            'allowed_branch_ids.*' => [
                'integer',
                Rule::exists('branches', 'id')->where(function ($query) use ($storeId): void {
                    $query->where('store_id', $storeId)
                        ->where('is_active', true)
                        ->where('lifecycle_status', 'active');
                }),
            ],
            'password' => [
                $target ? 'nullable' : 'required',
                'confirmed',
                $passwordRule,
            ],
            'is_active' => ['sometimes', 'boolean'],
            'reset_two_factor' => ['sometimes', 'boolean'],
            'version' => ['required', 'integer', 'min:0'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'email' => is_string($this->input('email'))
                ? strtolower(trim($this->input('email')))
                : $this->input('email'),
        ]);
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

            $role = UserRole::tryFrom((string) $this->input('role'));
            $branchId = $this->input('branch_id');

            if ($role === null) {
                return;
            }

            if ($role !== UserRole::Manager && ($branchId === null || $branchId === '')) {
                $validator->errors()->add(
                    'branch_id',
                    'برای این نقش، انتخاب شعبهٔ اصلی الزامی است.',
                );
            }
        }];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.unique' => 'این ایمیل قبلاً برای کاربر دیگری ثبت شده است.',
            'role.required' => 'نقش کاربر را انتخاب کنید.',
            'password.required' => 'برای کاربر جدید رمز عبور تعیین کنید.',
            'password.confirmed' => 'تکرار رمز عبور مطابقت ندارد.',
        ];
    }
}
