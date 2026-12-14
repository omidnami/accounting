<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\BackupRun;
use App\Models\Store;
use App\Services\Audit\AuditLogService;
use App\Services\Backup\BackupService;
use App\Services\Backup\EncryptedArchiveService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class BackupSettingsController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless($request->user()?->canManageStoreSettings(), 403);
        $store = $this->mainStore();
        $runs = BackupRun::query()
            ->where(fn ($query) => $query
                ->whereNull('store_id')
                ->orWhere('store_id', $store->id))
            ->with('actor:id,name')
            ->latest('started_at')
            ->latest('id')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (BackupRun $run): array => [
                'id' => $run->id,
                'status' => $run->status,
                'trigger' => $run->trigger,
                'actor' => $run->actor?->name,
                'file_name' => $run->file_name,
                'file_size' => $run->file_size,
                'checksum' => $run->checksum,
                'started_at' => $run->started_at->toIso8601String(),
                'finished_at' => $run->finished_at?->toIso8601String(),
                'duration_seconds' => $run->finished_at === null
                    ? null
                    : (int) $run->finished_at->diffInSeconds($run->started_at, true),
                'error_message' => $run->error_message,
            ]);
        $latestSuccess = BackupRun::query()
            ->where('status', 'succeeded')
            ->where(fn ($query) => $query
                ->whereNull('store_id')
                ->orWhere('store_id', $store->id))
            ->latest('started_at')
            ->first();
        $latestFailure = BackupRun::query()
            ->where('status', 'failed')
            ->where(fn ($query) => $query
                ->whereNull('store_id')
                ->orWhere('store_id', $store->id))
            ->latest('started_at')
            ->first();

        if ($latestSuccess !== null
            && $latestFailure !== null
            && $latestFailure->started_at->lte($latestSuccess->started_at)) {
            $latestFailure = null;
        }
        $staleAfterHours = 26;

        return Inertia::render('settings/Backups', [
            'runs' => $runs,
            'status' => [
                'stale' => $latestSuccess === null
                    || $latestSuccess->started_at->lt(now()->subHours($staleAfterHours)),
                'stale_after_hours' => $staleAfterHours,
                'latest_success_at' => $latestSuccess?->started_at->toIso8601String(),
                'latest_success_file' => $latestSuccess?->file_name,
                'latest_failure_at' => $latestFailure?->started_at->toIso8601String(),
                'latest_failure_message' => $latestFailure?->error_message,
                'retention_days' => (int) config('backup.retention_days', 30),
                'schedule' => 'روزانه ۰۲:۰۰',
                'passphrase_configured' => trim((string) config('backup.passphrase')) !== '',
            ],
        ]);
    }

    public function run(Request $request, BackupService $backups): RedirectResponse
    {
        abort_unless($request->user()?->canManageStoreSettings(), 403);
        $store = $this->mainStore();

        try {
            $path = $backups->create($request->user(), $store, 'manual');
        } catch (Throwable $exception) {
            throw ValidationException::withMessages(['backup' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'پشتیبان‌گیری رمزگذاری‌شده با موفقیت انجام شد: '.basename($path),
        ]);

        return to_route('backup-settings.index');
    }

    public function download(Request $request, string $file): BinaryFileResponse
    {
        abort_unless($request->user()?->canManageStoreSettings(), 403);
        $path = $this->existingBackupPath($file);

        abort_if($path === null, 404);

        try {
            $prepared = app(EncryptedArchiveService::class)->prepareForDownload($path);
        } catch (Throwable $exception) {
            abort(404, $exception->getMessage());
        }

        $response = response()->download($prepared['path'], basename($path), [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
        ]);

        return $prepared['temporary']
            ? $response->deleteFileAfterSend(true)
            : $response;
    }

    public function restore(Request $request, BackupService $backups): RedirectResponse
    {
        abort_unless($request->user()?->canManageStoreSettings(), 403);
        $validated = $request->validate([
            'file_name' => ['required', 'string', 'max:255'],
            'confirm' => ['accepted'],
        ]);
        $path = $this->existingBackupPath((string) $validated['file_name']);

        if ($path === null) {
            throw ValidationException::withMessages([
                'restore' => 'فایل پشتیبان انتخاب‌شده پیدا نشد.',
            ]);
        }

        return $this->performRestore($request, $backups, $path);
    }

    public function restoreUpload(Request $request, BackupService $backups): RedirectResponse
    {
        abort_unless($request->user()?->canManageStoreSettings(), 403);
        $validated = $request->validate([
            'backup_file' => ['required', 'file', 'max:1048576'],
            'confirm' => ['accepted'],
        ]);
        /** @var UploadedFile $file */
        $file = $validated['backup_file'];

        if (! str_ends_with(strtolower($file->getClientOriginalName()), '.bak.enc')) {
            throw ValidationException::withMessages([
                'backup_file' => 'فایل بازگردانی باید از نوع .bak.enc باشد.',
            ]);
        }

        $path = $file->getRealPath();
        $archive = app(EncryptedArchiveService::class);

        if (! $archive->isSelfContained($path)) {
            $local = $this->existingBackupPath($file->getClientOriginalName());

            if ($local === null || ! is_file($local.'.meta.json')) {
                throw ValidationException::withMessages([
                    'backup_file' => 'این فایل با فرمت قدیمی است و فایل meta همراه آن نیست. فایل را دوباره از لیست پشتیبان‌ها دانلود کنید.',
                ]);
            }

            copy($local.'.meta.json', $path.'.meta.json');

            try {
                return $this->performRestore($request, $backups, $path);
            } finally {
                @unlink($path.'.meta.json');
            }
        }

        return $this->performRestore($request, $backups, $path);
    }

    private function performRestore(
        Request $request,
        BackupService $backups,
        string $path,
    ): RedirectResponse {
        $lockPath = storage_path('framework/cache/backup-restore.lock');
        File::ensureDirectoryExists(dirname($lockPath));
        $lock = fopen($lockPath, 'c');

        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) {
                fclose($lock);
            }

            throw ValidationException::withMessages([
                'restore' => 'یک عملیات بازگردانی دیگر در حال اجراست.',
            ]);
        }

        set_time_limit(0);

        try {
            $backups->restore($path, database: true, files: true);
            $store = Store::query()->where('code', 'MAIN')->first();

            if ($store !== null) {
                app(AuditLogService::class)->record(
                    'backup_restored',
                    $store,
                    [],
                    ['file' => basename($path)],
                    'بازگردانی پشتیبان '.basename($path),
                );
            }
        } catch (Throwable $exception) {
            throw ValidationException::withMessages([
                'restore' => 'بازگردانی ناموفق بود: '.$exception->getMessage(),
            ]);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()
            ->route('login')
            ->with('status', 'بازگردانی پشتیبان با موفقیت انجام شد. لطفاً دوباره وارد شوید.');
    }

    private function existingBackupPath(string $file): ?string
    {
        $name = basename($file);

        if ($name !== $file
            || ! str_ends_with(strtolower($name), '.bak.enc')
            || str_contains($name, '..')) {
            return null;
        }

        $root = realpath((string) config('backup.path'));
        $path = rtrim((string) config('backup.path'), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$name;

        if ($root === false || ! is_file($path)) {
            return null;
        }

        $real = realpath($path);

        if ($real === false || ! str_starts_with($real, $root.DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $real;
    }

    private function mainStore(): Store
    {
        return Store::query()->where('code', 'MAIN')->firstOrFail();
    }
}
