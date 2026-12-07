<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class BankStatementMatchRequest extends FormRequest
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
            'statement_line_id' => ['required', 'integer', 'exists:bank_statement_lines,id'],
            'journal_entry_line_id' => ['required', 'integer', 'exists:journal_entry_lines,id'],
        ];
    }
}
