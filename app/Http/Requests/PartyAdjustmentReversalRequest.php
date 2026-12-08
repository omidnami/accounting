<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PartyAdjustmentReversalRequest extends FormRequest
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
        return [
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ];
    }
}
