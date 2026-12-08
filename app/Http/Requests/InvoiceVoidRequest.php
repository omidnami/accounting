<?php

namespace App\Http\Requests;

use App\Enums\InvoiceType;
use App\Models\Invoice;
use Illuminate\Foundation\Http\FormRequest;

class InvoiceVoidRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var Invoice|null $invoice */
        $invoice = $this->route('invoice');
        $user = $this->user();

        if ($invoice === null || $user === null) {
            return false;
        }

        return $invoice->type === InvoiceType::Sales
            ? $user->canConfirmSales() && $user->canApproveJournalEntries()
            : $user->canManagePurchases() && $user->canApproveJournalEntries();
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

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => 'دلیل ابطال فاکتور الزامی است.',
            'reason.min' => 'دلیل ابطال باید حداقل سه نویسه باشد.',
        ];
    }
}
