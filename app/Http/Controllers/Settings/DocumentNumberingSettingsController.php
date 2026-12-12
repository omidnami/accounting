<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\DocumentSequence;
use App\Models\FiscalYear;
use App\Models\Store;
use App\Services\Accounting\DocumentNumberService;
use App\Services\Accounting\DocumentSequenceProvisioningService;
use App\Services\Audit\AuditLogService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class DocumentNumberingSettingsController extends Controller
{
    private const TYPE_LABELS = [
        'journal_entry' => 'سند حسابداری',
        'sales_invoice' => 'فاکتور فروش',
        'sales_return' => 'برگشت فروش',
        'purchase_invoice' => 'فاکتور خرید',
        'purchase_return' => 'برگشت خرید',
        'quotation' => 'پیش‌فاکتور',
        'receipt' => 'دریافت',
        'payment' => 'پرداخت',
        'check' => 'چک',
        'stock_count' => 'شمارش انبار',
        'inventory_transfer' => 'انتقال انبار',
        'treasury_transfer' => 'انتقال وجه',
        'expense' => 'هزینه',
        'other_income' => 'سایر درآمد',
        'capital_contribution' => 'آورده سرمایه',
        'capital_withdrawal' => 'برداشت سرمایه',
        'party_adjustment' => 'تعدیل طرف‌حساب',
    ];

    public function __construct(
        private readonly DocumentSequenceProvisioningService $provisioning,
        private readonly AuditLogService $audit,
    ) {}

    public function edit(Request $request): Response
    {
        abort_unless($request->user()?->canManageStoreSettings(), 403);

        $store = Store::query()->where('code', 'MAIN')->firstOrFail();
        $years = FiscalYear::query()
            ->where('store_id', $store->id)
            ->orderByDesc('starts_on')
            ->get(['id', 'title', 'starts_on', 'ends_on', 'is_current']);

        $selectedYear = $this->selectedYear($request, $store);

        if ($selectedYear !== null) {
            $this->provisioning->ensureForFiscalYear($selectedYear);
        }

        $branches = Branch::query()
            ->where('store_id', $store->id)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'is_active']);

        $sequences = $selectedYear === null
            ? collect()
            : DocumentSequence::query()
                ->with('branch:id,code,name,is_active')
                ->where('store_id', $store->id)
                ->where('fiscal_year_id', $selectedYear->id)
                ->orderBy('branch_id')
                ->orderBy('document_type')
                ->get()
                ->map(fn (DocumentSequence $sequence): array => [
                    'id' => $sequence->id,
                    'branch_id' => $sequence->branch_id,
                    'branch_name' => $sequence->branch->name,
                    'branch_code' => $sequence->branch->code,
                    'document_type' => $sequence->document_type->value,
                    'document_type_label' => self::TYPE_LABELS[$sequence->document_type->value],
                    'prefix' => $sequence->prefix,
                    'pattern' => $sequence->pattern,
                    'next_number' => $sequence->next_number,
                    'padding' => $sequence->padding,
                    'reset_policy' => $sequence->reset_policy,
                    'is_active' => $sequence->is_active,
                    'last_allocated_at' => $sequence->last_allocated_at?->toDateTimeString(),
                    'preview' => $sequence->renderNumber($sequence->next_number),
                ]);

        return Inertia::render('settings/DocumentNumbering', [
            'fiscal_years' => $years,
            'selected_year_id' => $selectedYear?->id,
            'branches' => $branches,
            'sequences' => $sequences,
            'reset_policies' => [
                ['value' => 'fiscal_year', 'label' => 'هر سال مالی از ۱'],
                ['value' => 'never', 'label' => 'ادامه از سال قبل'],
            ],
            'tokens' => ['{prefix}', '{number}', '{year}', '{branch}', '{type}'],
        ]);
    }

    public function update(Request $request, DocumentSequence $sequence): RedirectResponse
    {
        abort_unless($request->user()?->canManageStoreSettings(), 403);

        $validated = $request->validate([
            'prefix' => ['required', 'string', 'max:30'],
            'pattern' => ['required', 'string', 'max:100'],
            'padding' => ['required', 'integer', 'between:1,12'],
            'reset_policy' => ['required', Rule::in(['fiscal_year', 'never'])],
            'is_active' => ['required', 'boolean'],
        ]);

        $pattern = trim((string) $validated['pattern']);
        $this->assertPattern($pattern);

        $preview = $sequence->renderPattern(
            trim((string) $validated['prefix']),
            $pattern,
            (int) $validated['padding'],
            $sequence->next_number,
        );

        if (app(DocumentNumberService::class)->numberExists(
            $sequence->document_type,
            $preview,
            $sequence->store_id,
            $sequence->branch_id,
            $sequence->fiscal_year_id,
        )) {
            throw ValidationException::withMessages([
                'pattern' => "شمارهٔ بعدی «{$preview}» قبلاً در اسناد استفاده شده است.",
            ]);
        }

        $old = [
            'prefix' => $sequence->prefix,
            'pattern' => $sequence->pattern,
            'padding' => $sequence->padding,
            'reset_policy' => $sequence->reset_policy,
            'is_active' => $sequence->is_active,
        ];

        $sequence->update([
            'prefix' => trim((string) $validated['prefix']),
            'pattern' => $pattern,
            'padding' => (int) $validated['padding'],
            'reset_policy' => $validated['reset_policy'],
            'is_active' => (bool) $validated['is_active'],
        ]);

        $this->audit->record('updated', $sequence, $old, [
            'prefix' => $sequence->prefix,
            'pattern' => $sequence->pattern,
            'padding' => $sequence->padding,
            'reset_policy' => $sequence->reset_policy,
            'is_active' => $sequence->is_active,
        ], 'تغییر تنظیمات شماره‌گذاری سند');

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'تنظیمات شماره‌گذاری ذخیره شد.',
        ]);

        return to_route('document-numbering-settings.edit', [
            'fiscal_year_id' => $sequence->fiscal_year_id,
        ]);
    }

    private function selectedYear(Request $request, Store $store): ?FiscalYear
    {
        $requested = $request->integer('fiscal_year_id');

        if ($requested > 0) {
            $year = FiscalYear::query()
                ->where('store_id', $store->id)
                ->find($requested);

            if ($year === null) {
                throw ValidationException::withMessages([
                    'fiscal_year_id' => 'سال مالی انتخاب‌شده معتبر نیست.',
                ]);
            }

            return $year;
        }

        return FiscalYear::query()
            ->where('store_id', $store->id)
            ->where('is_current', true)
            ->first()
            ?? FiscalYear::query()
                ->where('store_id', $store->id)
                ->orderByDesc('starts_on')
                ->first();
    }

    private function assertPattern(string $pattern): void
    {
        if (! str_contains($pattern, '{number}')) {
            throw ValidationException::withMessages([
                'pattern' => 'الگوی شماره باید شامل {number} باشد.',
            ]);
        }

        preg_match_all('/\{[^}]*\}/', $pattern, $matches);
        $allowed = ['{prefix}', '{number}', '{year}', '{branch}', '{type}'];

        foreach ($matches[0] as $token) {
            if (! in_array($token, $allowed, true)) {
                throw ValidationException::withMessages([
                    'pattern' => "توکن {$token} در الگوی شماره مجاز نیست.",
                ]);
            }
        }

        if (preg_match('/[{}]/', str_replace($allowed, '', $pattern)) === 1) {
            throw ValidationException::withMessages([
                'pattern' => 'الگوی شماره شامل آکولاد نامعتبر است.',
            ]);
        }
    }
}
