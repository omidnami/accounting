<?php

use App\Enums\UserRole;
use App\Models\BackupRun;
use App\Models\Store;
use App\Models\User;
use App\Services\Backup\BackupService;
use Database\Seeders\AccountingSetupSeeder;
use Database\Seeders\AccountSeeder;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery\MockInterface;

/**
 * @return array{store: Store, manager: User}
 */
function backupPanelContext(): array
{
    app(AccountSeeder::class)->run();
    app(AccountingSetupSeeder::class)->run();
    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $manager = User::factory()->create();
    $manager->forceFill(['role' => UserRole::Manager])->save();

    return compact('store', 'manager');
}

it('protects the backup panel by role', function () {
    $context = backupPanelContext();
    $accountant = User::factory()->create();
    $accountant->forceFill(['role' => UserRole::Accountant])->save();

    $this->actingAs($accountant)
        ->get(route('backup-settings.index'))
        ->assertForbidden();

    $this->actingAs($accountant)
        ->post(route('backup-settings.run'))
        ->assertForbidden();
});

it('shows backup status and runs a manual backup', function () {
    $this->withoutVite();
    $context = backupPanelContext();
    BackupRun::query()->create([
        'store_id' => $context['store']->id,
        'trigger' => 'command',
        'status' => 'succeeded',
        'file_name' => 'backup-old.bak.enc',
        'file_size' => 1024,
        'checksum' => str_repeat('a', 64),
        'started_at' => now()->subHour(),
        'finished_at' => now()->subHour()->addSeconds(12),
    ]);
    $this->mock(BackupService::class, function (MockInterface $mock): void {
        $mock->shouldReceive('create')
            ->once()
            ->withArgs(fn ($actor, $store, $trigger): bool => $trigger === 'manual')
            ->andReturn('/tmp/backup-new.bak.enc');
    });

    $this->actingAs($context['manager'])
        ->get(route('backup-settings.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/Backups')
            ->where('status.stale', false)
            ->where('runs.total', 1)
            ->where('status.latest_success_file', 'backup-old.bak.enc'));

    $this->actingAs($context['manager'])
        ->post(route('backup-settings.run'))
        ->assertRedirect(route('backup-settings.index'))
        ->assertSessionHasNoErrors();
});

it('reports a failed manual backup as a validation error', function () {
    $context = backupPanelContext();
    $this->mock(BackupService::class, function (MockInterface $mock): void {
        $mock->shouldReceive('create')
            ->once()
            ->andThrow(new RuntimeException('BACKUP_PASSPHRASE is required.'));
    });

    $this->actingAs($context['manager'])
        ->post(route('backup-settings.run'))
        ->assertRedirect()
        ->assertSessionHasErrors('backup');
});

it('returns a Persian error when the backup passphrase is not configured', function () {
    $context = backupPanelContext();
    config(['backup.passphrase' => null]);

    $this->actingAs($context['manager'])
        ->post(route('backup-settings.run'))
        ->assertRedirect()
        ->assertSessionHasErrors([
            'backup' => 'رمز عبور پشتیبان (BACKUP_PASSPHRASE) در تنظیمات سرور تعیین نشده است.',
        ]);

    expect(BackupRun::query()
        ->where('status', 'failed')
        ->where('error_message', 'like', '%BACKUP_PASSPHRASE%')
        ->exists())->toBeTrue();
});
