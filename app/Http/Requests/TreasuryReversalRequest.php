<?php

namespace App\Http\Requests;

use App\Enums\TreasuryReversalType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TreasuryReversalRequest extends FormRequest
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
        return [
            'submission_token' => ['required', 'uuid'],
            'document_type' => ['required', Rule::enum(TreasuryReversalType::class)],
            'document_id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'document_type.required' => 'نوع سند را انتخاب کنید.',
            'document_id.required' => 'سند موردنظر برای ابطال پیدا نشد.',
            'reason.required' => 'دلیل ابطال الزامی است.',
            'reason.min' => 'دلیل ابطال باید حداقل سه نویسه باشد.',
        ];
    }
}
