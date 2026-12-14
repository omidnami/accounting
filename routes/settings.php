<?php

use App\Http\Controllers\Settings\AccountPackSettingsController;
use App\Http\Controllers\Settings\BackupSettingsController;
use App\Http\Controllers\Settings\CompanySettingsController;
use App\Http\Controllers\Settings\CurrencySettingsController;
use App\Http\Controllers\Settings\DimensionSettingsController;
use App\Http\Controllers\Settings\DocumentNumberingSettingsController;
use App\Http\Controllers\Settings\MigrationPreflightController;
use App\Http\Controllers\Settings\ModuleSettingsController;
use App\Http\Controllers\Settings\MyActivityController;
use App\Http\Controllers\Settings\PrintSettingsController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Settings\UnitSettingsController;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('settings/company', [CompanySettingsController::class, 'edit'])
        ->name('company-settings.edit');
    Route::put('settings/company', [CompanySettingsController::class, 'update'])
        ->name('company-settings.update');
    Route::get('settings/company/logo', [CompanySettingsController::class, 'logo'])
        ->name('company-settings.logo');

    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->middleware(RequirePassword::class)
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    Route::get('settings/dimensions', [DimensionSettingsController::class, 'edit'])
        ->name('dimension-settings.edit');
    Route::post('settings/dimensions', [DimensionSettingsController::class, 'store'])
        ->name('dimension-settings.store');
    Route::patch('settings/dimensions/requirements', [DimensionSettingsController::class, 'updateRequirements'])
        ->name('dimension-settings.requirements');
    Route::patch('settings/dimensions/{dimensionValue}', [DimensionSettingsController::class, 'update'])
        ->name('dimension-settings.update');
    Route::delete('settings/dimensions/{dimensionValue}', [DimensionSettingsController::class, 'destroy'])
        ->name('dimension-settings.destroy');

    Route::get('settings/account-pack', [AccountPackSettingsController::class, 'edit'])
        ->name('account-pack.edit');
    Route::patch('settings/account-pack', [AccountPackSettingsController::class, 'update'])
        ->name('account-pack.update');
    Route::post('settings/account-pack/apply', [AccountPackSettingsController::class, 'apply'])
        ->name('account-pack.apply');

    Route::middleware('permission:core.modules.lifecycle.manage')->group(function (): void {
        Route::get('settings/modules', [ModuleSettingsController::class, 'edit'])
            ->name('module-settings.edit');
        Route::patch('settings/modules/{module}/enable', [ModuleSettingsController::class, 'enable'])
            ->name('module-settings.enable');
        Route::patch('settings/modules/{module}/disable', [ModuleSettingsController::class, 'disable'])
            ->name('module-settings.disable');
    });

    Route::get('settings/document-numbering', [DocumentNumberingSettingsController::class, 'edit'])
        ->name('document-numbering-settings.edit');
    Route::patch('settings/document-numbering/{sequence}', [DocumentNumberingSettingsController::class, 'update'])
        ->name('document-numbering-settings.update');

    Route::get('settings/units', [UnitSettingsController::class, 'edit'])
        ->name('unit-settings.edit');
    Route::post('settings/units', [UnitSettingsController::class, 'store'])
        ->name('unit-settings.store');
    Route::patch('settings/units/{unit}', [UnitSettingsController::class, 'update'])
        ->name('unit-settings.update');
    Route::patch('settings/units/{unit}/status', [UnitSettingsController::class, 'updateStatus'])
        ->name('unit-settings.status');

    Route::get('settings/currency', [CurrencySettingsController::class, 'edit'])
        ->name('currency-settings.edit');
    Route::post('settings/currency', [CurrencySettingsController::class, 'storeCurrency'])
        ->name('currency-settings.store');
    Route::patch('settings/currency/base', [CurrencySettingsController::class, 'updateBase'])
        ->name('currency-settings.base');
    Route::post('settings/currency/rates', [CurrencySettingsController::class, 'storeRate'])
        ->name('currency-settings.rates.store');

    Route::get('settings/cutover-readiness', [MigrationPreflightController::class, 'index'])
        ->name('cutover-readiness.index');
    Route::get('settings/cutover-readiness/export', [MigrationPreflightController::class, 'export'])
        ->name('cutover-readiness.export');

    Route::get('settings/backups', [BackupSettingsController::class, 'index'])
        ->name('backup-settings.index');
    Route::post('settings/backups', [BackupSettingsController::class, 'run'])
        ->middleware('throttle:3,1')
        ->name('backup-settings.run');
    Route::get('settings/backups/download/{file}', [BackupSettingsController::class, 'download'])
        ->where('file', '[A-Za-z0-9._-]+')
        ->name('backup-settings.download');
    Route::post('settings/backups/restore', [BackupSettingsController::class, 'restore'])
        ->middleware('throttle:3,1')
        ->name('backup-settings.restore');
    Route::post('settings/backups/restore-upload', [BackupSettingsController::class, 'restoreUpload'])
        ->middleware('throttle:3,1')
        ->name('backup-settings.restore-upload');

    Route::get('settings/print', [PrintSettingsController::class, 'edit'])
        ->name('print-settings.edit');
    Route::patch('settings/print', [PrintSettingsController::class, 'update'])
        ->name('print-settings.update');
    Route::post('settings/print/stations/{station}/rotate', [PrintSettingsController::class, 'rotateStation'])
        ->name('print-stations.rotate');
    Route::post('settings/print/stations/{station}/revoke', [PrintSettingsController::class, 'revokeStation'])
        ->name('print-stations.revoke');

    Route::inertia('settings/appearance', 'settings/Appearance')->name('appearance.edit');
    Route::get('settings/activity', MyActivityController::class)->name('my-activity.index');
});

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
