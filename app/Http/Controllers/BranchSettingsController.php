<?php

namespace App\Http\Controllers;

use App\Enums\InvoicePrintFormat;
use App\Enums\TreasuryAccountType;
use App\Enums\ValuationMethod;
use App\Models\Branch;
use App\Models\Store;
use App\Services\Branches\BranchSettingsService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class BranchSettingsController extends Controller
{
    public function edit(
        Request $request,
        Branch $branch,
        BranchSettingsService $settings,
    ): Response {
        $this->authorizeManager($request);
        $this->assertBranch($branch);

        return Inertia::render('branches/Settings', [
            ...$settings->data($branch),
            'update_url' => route('branches.settings.update', $branch),
        ]);
    }

    public function update(
        Request $request,
        Branch $branch,
        BranchSettingsService $settings,
    ): RedirectResponse {
        $this->authorizeManager($request);
        $this->assertBranch($branch);
        $validated = $request->validate([
            'valuation_method' => ['required', Rule::enum(ValuationMethod::class)],
            'allow_negative_cash' => ['required', 'boolean'],
            'allow_negative_bank' => ['required', 'boolean'],
            'default_cash_account_id' => [
                'nullable',
                'integer',
                Rule::exists('treasury_accounts', 'id')->where(
                    fn ($query) => $query
                        ->where('branch_id', $branch->id)
                        ->where('type', TreasuryAccountType::Cash->value),
                ),
            ],
            'default_bank_account_id' => [
                'nullable',
                'integer',
                Rule::exists('treasury_accounts', 'id')->where(
                    fn ($query) => $query
                        ->where('branch_id', $branch->id)
                        ->where('type', TreasuryAccountType::Bank->value),
                ),
            ],
            'default_card_account_id' => [
                'nullable',
                'integer',
                Rule::exists('treasury_accounts', 'id')->where(
                    fn ($query) => $query
                        ->where('branch_id', $branch->id)
                        ->where('type', TreasuryAccountType::Card->value),
                ),
            ],
            'invoice_print_format' => ['required', Rule::enum(InvoicePrintFormat::class)],
            'thermal_copies' => ['required', 'integer', 'between:1,5'],
            'invoice_header_note' => ['nullable', 'string', 'max:255'],
            'valuation_change_approved' => ['sometimes', 'boolean'],
            'valuation_change_reason' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $updated = $settings->update($branch, $validated, $request->user());
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['branch' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "تنظیمات شعبه «{$updated->name}» ذخیره شد.",
        ]);

        return to_route('branches.settings.edit', $updated);
    }

    private function authorizeManager(Request $request): void
    {
        abort_unless($request->user()?->canManageBranches(), 403);
    }

    private function assertBranch(Branch $branch): void
    {
        abort_unless((int) $branch->store_id === (int) $this->mainStore()->id, 404);
    }

    private function mainStore(): Store
    {
        return Store::query()->where('code', 'MAIN')->firstOrFail();
    }
}
