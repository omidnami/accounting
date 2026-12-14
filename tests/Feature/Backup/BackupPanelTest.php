<?php

use App\Enums\UserRole;
use App\Models\BackupRun;
use App\Models\Store;
use App\Models\User;
use App\Services\Backup\BackupService;
use Database\Seeders\AccountingSetupSeeder;
use Database\Seeders\AccountSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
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

it('downloads existing backups only for managers', function () {
    $context = backupPanelContext();
    $directory = sys_get_temp_dir().'/accounting-backup-download-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($directory);
    $file = 'backup-20261214-120000-abc12345.bak.enc';
    $meta = ['version' => 1, 'algorithm' => 'aes-256-cbc-pbkdf2', 'hmac' => str_repeat('a', 64)];
    file_put_contents($directory.'/'.$file, 'legacy-encrypted-content');
    file_put_contents(
        $directory.'/'.$file.'.meta.json',
        json_encode($meta, JSON_THROW_ON_ERROR),
    );
    config(['backup.path' => $directory]);

    $this->actingAs($context['manager'])
        ->get(route('backup-settings.download', ['file' => $file]))
        ->assertOk()
        ->assertDownload($file);

    $accountant = User::factory()->create();
    $accountant->forceFill(['role' => UserRole::Accountant])->save();
    $this->actingAs($accountant)
        ->get(route('backup-settings.download', ['file' => $file]))
        ->assertForbidden();

    $this->actingAs($context['manager'])
        ->get(route('backup-settings.download', ['file' => '../secret.bak.enc']))
        ->assertNotFound();

    File::deleteDirectory($directory);
});

it('restores an existing backup from the panel and logs the user out', function () {
    $context = backupPanelContext();
    $directory = sys_get_temp_dir().'/accounting-backup-restore-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($directory);
    $file = 'backup-20261214-120000-def67890.bak.enc';
    file_put_contents($directory.'/'.$file, 'encrypted-content');
    config(['backup.path' => $directory]);
    $this->mock(BackupService::class, function (MockInterface $mock): void {
        $mock->shouldReceive('restore')
            ->once()
            ->andReturnNull();
    });

    $this->actingAs($context['manager'])
        ->post(route('backup-settings.restore'), [
            'file_name' => $file,
            'confirm' => true,
        ])
        ->assertRedirect(route('login'))
        ->assertSessionHas('status');

    File::deleteDirectory($directory);
});

it('restores an uploaded backup file after explicit confirmation', function () {
    $context = backupPanelContext();
    $this->mock(BackupService::class, function (MockInterface $mock): void {
        $mock->shouldReceive('restore')
            ->once()
            ->andReturnNull();
    });

    $this->actingAs($context['manager'])
        ->post(route('backup-settings.restore-upload'), [
            'backup_file' => UploadedFile::fake()->createWithContent(
                'customer-backup.bak.enc',
                "ACCOUNTING-BACKUP-V1\n".json_encode([
                    'version' => 1,
                    'algorithm' => 'aes-256-cbc-pbkdf2',
                    'hmac' => str_repeat('a', 64),
                ], JSON_THROW_ON_ERROR)."\nencrypted-content",
            ),
            'confirm' => true,
        ])
        ->assertRedirect(route('login'))
        ->assertSessionHas('status');
});
