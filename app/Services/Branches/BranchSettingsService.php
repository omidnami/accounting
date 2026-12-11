<?php

namespace App\Services\Branches;

use App\Enums\InvoicePrintFormat;
use App\Enums\TreasuryAccountType;
use App\Enums\ValuationMethod;
use App\Models\Branch;
use App\Models\DocumentSequence;
use App\Models\FiscalYear;
use App\Models\TreasuryAccount;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\DocumentSequenceProvisioningService;
use App\Services\Audit\AuditLogService;
use App\Services\Printing\PrintSettingsService;
use App\Services\Treasury\TreasuryAccountService;
use Illuminate\Support\Facades\DB;

class BranchSettingsService
{
    private const DOCUMENT_TYPE_LABELS = [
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
        private readonly PrintSettingsService $printSettings,
        private readonly TreasuryAccountService $treasuryAccounts,
        private readonly DocumentSequenceProvisioningService $sequences,
        private readonly BranchValuationService $valuation,
        private readonly AuditLogService $audit,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function data(Branch $branch): array
    {
        $branch->loadMissing(['warehouses']);
        $this->sequences->ensureForBranch($branch);
        $accounts = TreasuryAccount::query()
            ->where('store_id', $branch->store_id)
            ->where('branch_id', $branch->id)
            ->with('glAccount:id,code,name')
            ->orderBy('type')
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();
        $defaults = [];

        foreach (TreasuryAccountType::cases() as $type) {
            $defaults[$type->value] = $accounts
                ->first(fn (TreasuryAccount $account): bool => $account->type === $type && $account->is_default)
                ?->id;
        }

        $fiscalYear = FiscalYear::query()
            ->where('store_id', $branch->store_id)
            ->where('is_current', true)
            ->first()
            ?? FiscalYear::query()
                ->where('store_id', $branch->store_id)
                ->orderByDesc('starts_on')
                ->first();
        $sequences = [];

        if ($fiscalYear !== null) {
            $sequences = DocumentSequence::query()
                ->with(['branch:id,code', 'fiscalYear:id,title'])
                ->where('store_id', $branch->store_id)
                ->where('branch_id', $branch->id)
                ->where('fiscal_year_id', $fiscalYear->id)
                ->orderBy('document_type')
                ->get()
                ->map(fn (DocumentSequence $sequence): array => [
                    'id' => $sequence->id,
                    'document_type' => $sequence->document_type->value,
                    'document_type_label' => self::DOCUMENT_TYPE_LABELS[$sequence->document_type->value],
                    'prefix' => $sequence->prefix,
                    'pattern' => $sequence->pattern,
                    'next_number' => $sequence->next_number,
                    'padding' => $sequence->padding,
                    'is_active' => $sequence->is_active,
                    'preview' => $sequence->renderNumber($sequence->next_number),
                ])
                ->values()
                ->all();
        }

        $valuationStatus = $this->valuation->status($branch);

        $warehouses = $branch->warehouses()
            ->withCount(['inventoryMovements', 'inventoryBalances'])
            ->orderByDesc('is_default')
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get()
            ->map(fn (Warehouse $warehouse): array => [
                'id' => $warehouse->id,
                'code' => $warehouse->code,
                'name' => $warehouse->name,
                'is_default' => $warehouse->is_default,
                'is_active' => $warehouse->is_active,
                'activated_on' => $warehouse->activated_on?->toDateString(),
                'movements_count' => $warehouse->inventory_movements_count,
                'balances_count' => $warehouse->inventory_balances_count,
            ])
            ->values()
            ->all();

        return [
            'branch' => [
                'id' => $branch->id,
                'code' => $branch->code,
                'name' => $branch->name,
                'phone' => $branch->phone,
                'address' => $branch->address,
                'is_default' => $branch->is_default,
                'status' => $branch->lifecycle_status->value,
                'status_label' => $branch->lifecycle_status->label(),
                'opening_status' => $branch->opening_status->value,
                'opening_status_label' => $branch->opening_status->label(),
                'activated_on' => $branch->activated_on?->toDateString(),
                'valuation_method' => $branch->valuation_method->value,
                'valuation_locked' => $valuationStatus['locked'],
                'allow_negative_cash' => $branch->allow_negative_cash,
                'allow_negative_bank' => $branch->allow_negative_bank,
            ],
            'valuation' => $valuationStatus,
            'valuation_methods' => collect(ValuationMethod::cases())
                ->map(fn (ValuationMethod $method): array => [
                    'value' => $method->value,
                    'label' => $method->label(),
                ])
                ->values()
                ->all(),
            'treasury' => [
                'accounts' => $accounts->map(fn (TreasuryAccount $account): array => [
                    'id' => $account->id,
                    'code' => $account->code,
                    'name' => $account->name,
                    'type' => $account->type->value,
                    'type_label' => self::treasuryTypeLabel($account->type),
                    'is_default' => $account->is_default,
                    'is_active' => $account->is_active,
                    'gl_account' => [
                        'code' => $account->glAccount?->code,
                        'name' => $account->glAccount?->name,
                    ],
                ])->values()->all(),
                'defaults' => $defaults,
                'types' => collect(TreasuryAccountType::cases())
                    ->map(fn (TreasuryAccountType $type): array => [
                        'value' => $type->value,
                        'label' => self::treasuryTypeLabel($type),
                    ])
                    ->values()
                    ->all(),
            ],
            'warehouses' => $warehouses,
            'numbering' => [
                'fiscal_year_title' => $fiscalYear?->title,
                'sequences' => $sequences,
            ],
            'print' => [
                ...$this->printSettings->forBranch($branch),
                'formats' => collect(InvoicePrintFormat::cases())
                    ->map(fn (InvoicePrintFormat $format): array => [
                        'value' => $format->value,
                        'label' => self::printFormatLabel($format),
                        'is_thermal' => $format->isThermal(),
                    ])
                    ->values()
                    ->all(),
            ],
        ];
    }

    /**
     * @param  array{
     *     valuation_method: string,
     *     allow_negative_cash: bool,
     *     allow_negative_bank: bool,
     *     default_cash_account_id?: int|null,
     *     default_bank_account_id?: int|null,
     *     default_card_account_id?: int|null,
     *     invoice_print_format: string,
     *     thermal_copies: int,
     *     invoice_header_note?: string|null,
     *     valuation_change_approved?: bool,
     *     valuation_change_reason?: string|null
     * }  $data
     */
    public function update(Branch $branch, array $data, User $actor): Branch
    {
        return DB::transaction(function () use ($branch, $data, $actor): Branch {
            $locked = Branch::query()
                ->whereKey($branch->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $requestedValuation = ValuationMethod::from($data['valuation_method']);
            $valuationChanged = $requestedValuation !== $locked->valuation_method;
            $usedException = false;

            if ($valuationChanged) {
                $usedException = $this->valuation->assertChangeAllowed(
                    $locked,
                    $requestedValuation,
                    $actor,
                    (bool) ($data['valuation_change_approved'] ?? false),
                    $data['valuation_change_reason'] ?? null,
                );
            }

            $old = [
                'valuation_method' => $locked->valuation_method->value,
                'allow_negative_cash' => $locked->allow_negative_cash,
                'allow_negative_bank' => $locked->allow_negative_bank,
                'print' => $this->printSettings->forBranch($locked),
                'treasury_defaults' => $this->currentTreasuryDefaults($locked),
            ];

            $updatedFields = [
                'valuation_method' => $requestedValuation,
                'allow_negative_cash' => (bool) $data['allow_negative_cash'],
                'allow_negative_bank' => (bool) $data['allow_negative_bank'],
            ];

            if ($usedException) {
                $valuationStatus = $this->valuation->status($locked);
                $updatedFields += [
                    'valuation_method_changed_at' => now(),
                    'valuation_method_changed_by' => $actor->id,
                    'valuation_method_changed_fiscal_year_id' => $valuationStatus['current_fiscal_year_id'],
                    'valuation_method_change_reason' => trim((string) ($data['valuation_change_reason'] ?? '')),
                ];
            }

            $locked->update($updatedFields);

            $this->printSettings->update($locked, [
                'format' => InvoicePrintFormat::from($data['invoice_print_format']),
                'copies' => (int) $data['thermal_copies'],
                'header_note' => isset($data['invoice_header_note'])
                    ? trim((string) $data['invoice_header_note']) ?: null
                    : null,
            ]);

            $defaultMap = [
                TreasuryAccountType::Cash->value => $data['default_cash_account_id'] ?? null,
                TreasuryAccountType::Bank->value => $data['default_bank_account_id'] ?? null,
                TreasuryAccountType::Card->value => $data['default_card_account_id'] ?? null,
            ];
            $currentDefaults = $this->currentTreasuryDefaults($locked);

            foreach (TreasuryAccountType::cases() as $type) {
                $requestedId = $defaultMap[$type->value] === null
                    ? null
                    : (int) $defaultMap[$type->value];

                if ($currentDefaults[$type->value] === $requestedId) {
                    continue;
                }

                $this->treasuryAccounts->setBranchDefault($locked, $type, $requestedId);
            }

            $locked->refresh();
            $new = [
                'valuation_method' => $locked->valuation_method->value,
                'allow_negative_cash' => $locked->allow_negative_cash,
                'allow_negative_bank' => $locked->allow_negative_bank,
                'print' => $this->printSettings->forBranch($locked),
                'treasury_defaults' => $this->currentTreasuryDefaults($locked),
            ];

            if ($valuationChanged) {
                $this->audit->record(
                    'branch_valuation_method_changed',
                    $locked,
                    ['valuation_method' => $old['valuation_method']],
                    [
                        'valuation_method' => $new['valuation_method'],
                        'used_new_year_exception' => $usedException,
                        'approved_by' => $usedException ? $actor->id : null,
                        'reason' => $usedException
                            ? trim((string) ($data['valuation_change_reason'] ?? ''))
                            : null,
                        'fiscal_year_id' => $locked->valuation_method_changed_fiscal_year_id,
                    ],
                    "تغییر روش ارزش‌گذاری شعبه {$locked->name}",
                );
            }

            if ($old !== $new) {
                $this->audit->record(
                    'branch_settings_updated',
                    $locked,
                    $old,
                    $new,
                    "تغییر تنظیمات شعبه {$locked->name}",
                );
            }

            return $locked;
        }, attempts: 3);
    }

    /**
     * @return array<string, int|null>
     */
    private function currentTreasuryDefaults(Branch $branch): array
    {
        $defaults = [];

        foreach (TreasuryAccountType::cases() as $type) {
            $defaultId = TreasuryAccount::query()
                ->where('branch_id', $branch->id)
                ->where('type', $type)
                ->where('is_default', true)
                ->value('id');
            $defaults[$type->value] = $defaultId === null ? null : (int) $defaultId;
        }

        return $defaults;
    }

    private static function treasuryTypeLabel(TreasuryAccountType $type): string
    {
        return match ($type) {
            TreasuryAccountType::Cash => 'صندوق',
            TreasuryAccountType::Bank => 'بانک',
            TreasuryAccountType::Card => 'کارت',
        };
    }

    private static function printFormatLabel(InvoicePrintFormat $format): string
    {
        return match ($format) {
            InvoicePrintFormat::Thermal58 => 'حرارتی ۵۸ میلی‌متری',
            InvoicePrintFormat::Thermal80 => 'حرارتی ۸۰ میلی‌متری',
            InvoicePrintFormat::A5 => 'A5',
            InvoicePrintFormat::A4 => 'A4',
        };
    }
}
