<?php

use App\Enums\BranchStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\DocumentSequence;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\FiscalYearSetupService;
use App\Services\Branches\BranchManagementService;
use Database\Seeders\StoreSeeder;
use Illuminate\Support\Facades\DB;

/**
 * @return array{store: Store, manager: User, default: Branch}
 */
function branchLifecycleContext(): array
{
    app(StoreSeeder::class)->run();
    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $default = $store->defaultBranch()->firstOrFail();
    app(FiscalYearSetupService::class)->setupJalaliYear($store, 1405);
    $manager = User::factory()->create(['role' => UserRole::Manager]);
    $manager->forceFill(['branch_id' => $default->id])->save();

    return compact('store', 'manager', 'default');
}

it('moves a draft branch through active and inactive states with audit', function () {
    $context = branchLifecycleContext();
    $service = app(BranchManagementService::class);
    $branch = $service->create($context['store'], [
        'code' => 'DRAFT-BRANCH',
        'name' => 'شعبه پیش‌نویس',
        'phone' => null,
        'address' => null,
        'status' => BranchStatus::Draft->value,
    ]);

    expect($branch->lifecycle_status)->toBe(BranchStatus::Draft)
        ->and($branch->is_active)->toBeFalse()
        ->and($branch->opening_status->value)->toBe('pending')
        ->and($branch->activated_on)->toBeNull()
        ->and(fn () => $service->setDefault($branch))
        ->toThrow(DomainException::class)
        ->and(fn () => $service->activate($branch))
        ->toThrow(DomainException::class, 'Opening');

    $zeroOpening = $service->declareZeroOpening($branch, $context['manager']);
    $branch->refresh();

    expect($branch->opening_status->value)->toBe('zero_opening')
        ->and($branch->activated_on)->not->toBeNull()
        ->and($zeroOpening->status)->toBe('zero')
        ->and($zeroOpening->journal_entry_id)->toBeNull()
        ->and(AuditLog::query()
            ->where('event', 'branch_zero_opening_declared')
            ->where('auditable_id', $branch->id)
            ->exists())->toBeTrue();

    $active = $service->activate($branch);

    expect($active->lifecycle_status)->toBe(BranchStatus::Active)
        ->and($active->is_active)->toBeTrue()
        ->and($active->activated_on)->not->toBeNull()
        ->and(AuditLog::query()
            ->where('event', 'branch_activated')
            ->where('auditable_id', $branch->id)
            ->exists())->toBeTrue();

    $inactive = $service->deactivate($active);

    expect($inactive->lifecycle_status)->toBe(BranchStatus::Inactive)
        ->and($inactive->is_active)->toBeFalse()
        ->and(AuditLog::query()
            ->where('event', 'branch_deactivated')
            ->where('auditable_id', $branch->id)
            ->exists())->toBeTrue();
});

it('deletes a branch without history and its setup records', function () {
    $context = branchLifecycleContext();
    $service = app(BranchManagementService::class);
    $branch = $service->create($context['store'], [
        'code' => 'DELETE-ME',
        'name' => 'شعبه حذف‌شدنی',
        'phone' => null,
        'address' => null,
        'status' => BranchStatus::Draft->value,
    ]);
    $branchId = $branch->id;

    expect(DocumentSequence::query()->where('branch_id', $branchId)->exists())->toBeTrue()
        ->and(Warehouse::query()->where('branch_id', $branchId)->exists())->toBeTrue();

    $service->delete($branch);

    expect(Branch::query()->whereKey($branchId)->exists())->toBeFalse()
        ->and(DocumentSequence::query()->where('branch_id', $branchId)->exists())->toBeFalse()
        ->and(Warehouse::query()->where('branch_id', $branchId)->exists())->toBeFalse()
        ->and(AuditLog::query()
            ->where('event', 'branch_deleted')
            ->where('auditable_id', $branchId)
            ->exists())->toBeTrue();
});

it('refuses to delete a branch with operational history', function () {
    $context = branchLifecycleContext();
    $service = app(BranchManagementService::class);
    $branch = $service->create($context['store'], [
        'code' => 'HAS-HISTORY',
        'name' => 'شعبه دارای سابقه',
        'phone' => null,
        'address' => null,
        'status' => BranchStatus::Draft->value,
    ]);
    $fiscalYear = $context['store']->fiscalYears()
        ->where('is_current', true)
        ->firstOrFail();
    DB::table('opening_batches')->insert([
        'store_id' => $context['store']->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'opening_scope' => 'fiscal_year',
        'opening_date' => '2026-05-01',
        'status' => 'draft',
        'idempotency_key' => 'branch-delete-history',
        'request_hash' => str_repeat('a', 64),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(fn () => $service->delete($branch))
        ->toThrow(DomainException::class, 'Opening ثبت‌شده');

    expect(Branch::query()->whereKey($branch->id)->exists())->toBeTrue();
});

it('refuses to delete the default or an active branch', function () {
    $context = branchLifecycleContext();
    $service = app(BranchManagementService::class);
    $active = $service->create($context['store'], [
        'code' => 'ACTIVE-ONE',
        'name' => 'شعبه فعال',
        'phone' => null,
        'address' => null,
    ]);
    $service->declareZeroOpening($active, $context['manager']);
    $active = $service->activate($active);

    expect(fn () => $service->delete($context['default']))
        ->toThrow(DomainException::class, 'پیش‌فرض')
        ->and(fn () => $service->delete($active))
        ->toThrow(DomainException::class, 'غیرفعال');
});
