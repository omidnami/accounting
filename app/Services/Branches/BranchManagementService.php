<?php

namespace App\Services\Branches;

use App\Enums\BranchOpeningStatus;
use App\Enums\BranchStatus;
use App\Models\Branch;
use App\Models\InventoryTransfer;
use App\Models\OpeningBatch;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\DocumentSequenceProvisioningService;
use App\Services\Audit\AuditLogService;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class BranchManagementService
{
    public function __construct(
        private readonly DocumentSequenceProvisioningService $sequences,
        private readonly AuditLogService $audit,
    ) {}

    /**
     * @param  array{code: string, name: string, phone: string|null, address: string|null, allow_presale?: bool, default_supplier_id?: int|null, activated_on: string|null}  $data
     */
    public function create(Store $store, array $data): Branch
    {
        try {
            return DB::transaction(function () use ($store, $data): Branch {
                $branch = Branch::query()->create([
                    'store_id' => $store->id,
                    'code' => mb_strtoupper(trim($data['code']), 'UTF-8'),
                    'name' => trim($data['name']),
                    'phone' => $data['phone'],
                    'address' => $data['address'],
                    'is_default' => false,
                    'is_active' => false,
                    'lifecycle_status' => BranchStatus::Draft,
                    'opening_status' => BranchOpeningStatus::Pending,
                    'allow_presale' => $data['allow_presale'] ?? true,
                    'default_supplier_id' => $data['default_supplier_id'] ?? null,
                    'activated_on' => $data['activated_on'] ?? null,
                ]);

                Warehouse::query()->create([
                    'store_id' => $store->id,
                    'branch_id' => $branch->id,
                    'code' => 'MAIN',
                    'name' => 'انبار اصلی',
                    'is_default' => true,
                    'is_active' => true,
                    'activated_on' => $data['activated_on'] ?? null,
                ]);

                $this->sequences->ensureForBranch($branch);
                $branch->refresh();
                $this->audit->record(
                    'branch_created',
                    $branch,
                    [],
                    [
                        'code' => $branch->code,
                        'name' => $branch->name,
                        'lifecycle_status' => $branch->lifecycle_status->value,
                        'opening_status' => $branch->opening_status->value,
                        'allow_presale' => $branch->allow_presale,
                        'default_supplier_id' => $branch->default_supplier_id,
                    ],
                    "ایجاد شعبه {$branch->name}",
                );

                return $branch;
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            throw new DomainException('کد شعبه در این فروشگاه قبلاً استفاده شده است.');
        }
    }

    /**
     * @param  array{code: string, name: string, phone: string|null, address: string|null, allow_presale?: bool, default_supplier_id?: int|null, activated_on?: string|null}  $data
     */
    public function update(Branch $branch, array $data): Branch
    {
        try {
            $oldSettings = [
                'allow_presale' => $branch->allow_presale,
                'default_supplier_id' => $branch->default_supplier_id,
            ];
            $branch->update([
                'code' => mb_strtoupper(trim($data['code']), 'UTF-8'),
                'name' => trim($data['name']),
                'phone' => $data['phone'],
                'address' => $data['address'],
                'allow_presale' => array_key_exists('allow_presale', $data)
                    ? (bool) $data['allow_presale']
                    : $branch->allow_presale,
                'default_supplier_id' => array_key_exists('default_supplier_id', $data)
                    ? $data['default_supplier_id']
                    : $branch->default_supplier_id,
                'activated_on' => array_key_exists('activated_on', $data)
                    ? $data['activated_on']
                    : $branch->activated_on?->toDateString(),
            ]);

            $branch->refresh();
            $newSettings = [
                'allow_presale' => $branch->allow_presale,
                'default_supplier_id' => $branch->default_supplier_id,
            ];

            if ($oldSettings !== $newSettings) {
                $this->audit->record(
                    'branch_settings_updated',
                    $branch,
                    $oldSettings,
                    $newSettings,
                    "تغییر تنظیمات عملیاتی شعبه {$branch->name}",
                );
            }

            return $branch;
        } catch (UniqueConstraintViolationException) {
            throw new DomainException('کد شعبه در این فروشگاه قبلاً استفاده شده است.');
        }
    }

    public function setDefault(Branch $branch): void
    {
        if (! $branch->is_active || $branch->lifecycle_status !== BranchStatus::Active) {
            throw new DomainException('شعبهٔ غیرفعال را نمی‌توان شعبهٔ پیش‌فرض کرد.');
        }

        DB::transaction(function () use ($branch): void {
            Branch::query()
                ->where('store_id', $branch->store_id)
                ->lockForUpdate()
                ->update(['is_default' => false]);
            Branch::query()
                ->whereKey($branch->id)
                ->update(['is_default' => true]);
        }, attempts: 3);

        $branch->refresh();
        $this->audit->record(
            'branch_default_changed',
            $branch,
            ['is_default' => false],
            ['is_default' => true],
            "انتخاب شعبهٔ پیش‌فرض {$branch->name}",
        );
        session(['active_branch_id' => $branch->id]);
    }

    public function updateStatus(Branch $branch, bool $active): Branch
    {
        return $active ? $this->activate($branch) : $this->deactivate($branch);
    }

    public function activate(Branch $branch): Branch
    {
        if ($branch->lifecycle_status === BranchStatus::Active && $branch->is_active) {
            return $branch;
        }

        if (! $branch->opening_status->allowsActivation()) {
            throw new DomainException('ابتدا Opening شعبه را ثبت کنید یا شعبهٔ صفر را اعلام کنید.');
        }

        $old = $branch->lifecycle_status->value;
        $branch->update([
            'lifecycle_status' => BranchStatus::Active,
            'is_active' => true,
            'activated_on' => $branch->activated_on?->toDateString() ?? now()->toDateString(),
        ]);
        $branch->refresh();
        $this->audit->record(
            'branch_activated',
            $branch,
            ['lifecycle_status' => $old, 'is_active' => false],
            ['lifecycle_status' => BranchStatus::Active->value, 'is_active' => true],
            "فعال‌سازی شعبه {$branch->name}",
        );

        return $branch;
    }

    public function deactivate(Branch $branch): Branch
    {
        if ($branch->lifecycle_status === BranchStatus::Inactive && ! $branch->is_active) {
            return $branch;
        }

        if ($branch->lifecycle_status === BranchStatus::Draft) {
            throw new DomainException('شعبهٔ پیش‌نویس را نمی‌توان غیرفعال کرد؛ آن را فعال یا حذف کنید.');
        }

        if ($branch->is_default) {
            throw new DomainException('شعبهٔ پیش‌فرض را ابتدا تغییر دهید و سپس غیرفعال کنید.');
        }

        if ($branch->users()->exists()) {
            throw new DomainException('ابتدا کارمندان این شعبه را به شعبهٔ دیگری منتقل کنید.');
        }

        if (InventoryTransfer::query()
            ->whereIn('status', ['in_transit', 'partially_received'])
            ->where(function ($query) use ($branch): void {
                $query->where('branch_id', $branch->id)
                    ->orWhere('destination_branch_id', $branch->id);
            })
            ->exists()) {
            throw new DomainException('شعبه دارای انتقال در راه یا دریافت جزئی است و قابل غیرفعال‌سازی نیست.');
        }

        $activeBranches = Branch::query()
            ->where('store_id', $branch->store_id)
            ->where('is_active', true)
            ->where('lifecycle_status', BranchStatus::Active)
            ->lockForUpdate()
            ->get(['id']);

        if ($activeBranches->count() <= 1) {
            throw new DomainException('حداقل یک شعبهٔ فعال باید باقی بماند.');
        }

        $branch->update([
            'lifecycle_status' => BranchStatus::Inactive,
            'is_active' => false,
        ]);
        $branch->refresh();
        $this->audit->record(
            'branch_deactivated',
            $branch,
            ['lifecycle_status' => BranchStatus::Active->value, 'is_active' => true],
            ['lifecycle_status' => BranchStatus::Inactive->value, 'is_active' => false],
            "غیرفعال‌سازی شعبه {$branch->name}",
        );

        if ((int) session('active_branch_id') === (int) $branch->id) {
            $default = Branch::query()
                ->where('store_id', $branch->store_id)
                ->where('is_default', true)
                ->first();
            session(['active_branch_id' => $default?->id]);
        }

        return $branch;
    }

    public function declareZeroOpening(Branch $branch, User $actor): OpeningBatch
    {
        if ($branch->opening_status === BranchOpeningStatus::ZeroOpening) {
            return OpeningBatch::query()
                ->where('store_id', $branch->store_id)
                ->where('branch_id', $branch->id)
                ->where('scope_key', 'branch_inception')
                ->where('status', 'zero')
                ->firstOrFail();
        }

        if ($branch->opening_status !== BranchOpeningStatus::Pending) {
            throw new DomainException('برای این شعبه قبلاً Opening ثبت شده است.');
        }

        if ($branch->lifecycle_status === BranchStatus::Active) {
            throw new DomainException('شعبهٔ فعال نیاز به اعلام شعبهٔ صفر ندارد.');
        }

        $store = $branch->store()->firstOrFail();
        $fiscalYear = $store->fiscalYears()
            ->where('is_current', true)
            ->first();

        if ($fiscalYear === null) {
            throw new DomainException('برای ثبت Opening، سال مالی جاری الزامی است.');
        }

        $activatedOn = $branch->activated_on?->toDateString() ?? now()->toDateString();

        return DB::transaction(function () use (
            $branch,
            $actor,
            $fiscalYear,
            $activatedOn,
        ): OpeningBatch {
            $branch->update([
                'activated_on' => $activatedOn,
                'opening_status' => BranchOpeningStatus::ZeroOpening,
            ]);
            $payload = [
                'store_id' => $branch->store_id,
                'branch_id' => $branch->id,
                'fiscal_year_id' => $fiscalYear->id,
                'opening_date' => $activatedOn,
            ];
            $batch = OpeningBatch::query()->create([
                'store_id' => $branch->store_id,
                'branch_id' => $branch->id,
                'fiscal_year_id' => $fiscalYear->id,
                'opening_scope' => 'branch_inception',
                'scope_key' => 'branch_inception',
                'opening_date' => $activatedOn,
                'status' => 'zero',
                'notes' => 'اعلام صریح شعبهٔ صفر',
                'idempotency_key' => "branch-zero-opening:{$branch->id}",
                'request_hash' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
                'created_by' => $actor->id,
                'posted_by' => $actor->id,
                'posted_at' => now(),
            ]);
            $branch->refresh();
            $this->audit->record(
                'branch_zero_opening_declared',
                $branch,
                ['opening_status' => BranchOpeningStatus::Pending->value],
                [
                    'opening_status' => BranchOpeningStatus::ZeroOpening->value,
                    'opening_batch_id' => $batch->id,
                    'activated_on' => $activatedOn,
                ],
                "اعلام شعبهٔ صفر {$branch->name}",
            );

            return $batch;
        }, attempts: 3);
    }

    public function delete(Branch $branch): void
    {
        if ($branch->is_default) {
            throw new DomainException('شعبهٔ پیش‌فرض قابل حذف نیست.');
        }

        if ($branch->lifecycle_status === BranchStatus::Active) {
            throw new DomainException('ابتدا شعبه را غیرفعال کنید و سپس حذف کنید.');
        }

        if ($branch->users()->exists()) {
            throw new DomainException('شعبه دارای کارمند قابل حذف نیست.');
        }

        foreach (self::HISTORY_TABLES as $table) {
            if ($table === 'opening_batches') {
                continue;
            }

            if (DB::table($table)->where('branch_id', $branch->id)->exists()) {
                throw new DomainException(
                    'این شعبه سابقهٔ عملیاتی دارد و قابل حذف نیست؛ فقط غیرفعال‌سازی مجاز است.',
                );
            }
        }

        if (DB::table('opening_batches')
            ->where('branch_id', $branch->id)
            ->where('status', '!=', 'zero')
            ->exists()) {
            throw new DomainException(
                'این شعبه Opening ثبت‌شده دارد و قابل حذف نیست؛ فقط غیرفعال‌سازی مجاز است.',
            );
        }

        if (DB::table('product_serials')
            ->whereIn(
                'warehouse_id',
                Warehouse::query()->where('branch_id', $branch->id)->select('id'),
            )
            ->exists()) {
            throw new DomainException(
                'این شعبه سابقهٔ سریال انبار دارد و قابل حذف نیست؛ فقط غیرفعال‌سازی مجاز است.',
            );
        }

        try {
            DB::transaction(function () use ($branch): void {
                $this->audit->record(
                    'branch_deleted',
                    $branch,
                    [
                        'code' => $branch->code,
                        'name' => $branch->name,
                        'lifecycle_status' => $branch->lifecycle_status->value,
                    ],
                    [],
                    "حذف شعبه {$branch->name}",
                );
                DB::table('document_sequences')->where('branch_id', $branch->id)->delete();
                DB::table('opening_batches')
                    ->where('branch_id', $branch->id)
                    ->where('status', 'zero')
                    ->delete();
                Warehouse::query()->where('branch_id', $branch->id)->delete();
                $branch->delete();
            }, attempts: 3);
        } catch (QueryException $exception) {
            throw new DomainException(
                'این شعبه به داده‌های دیگری متصل است و قابل حذف نیست؛ فقط غیرفعال‌سازی مجاز است.',
            );
        }
    }

    /** @var array<int, string> */
    private const HISTORY_TABLES = [
        'invoices',
        'journal_entries',
        'inventory_movements',
        'inventory_balances',
        'inventory_batch_balances',
        'inventory_alerts',
        'inventory_reservations',
        'inventory_openings',
        'opening_batches',
        'stock_counts',
        'inventory_transfers',
        'treasury_accounts',
        'treasury_allocation_batches',
        'treasury_netting_batches',
        'treasury_vouchers',
        'treasury_transfers',
        'treasury_reversals',
        'bank_statement_imports',
        'party_adjustments',
        'capital_transactions',
        'invoice_voids',
        'return_refunds',
        'receipts',
        'payments',
        'checks',
        'print_stations',
        'print_jobs',
        'pos_sessions',
        'dimension_values',
    ];
}
