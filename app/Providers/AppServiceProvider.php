<?php

namespace App\Providers;

use App\Listeners\SecurityAuditListener;
use App\Modules\Pos\Contracts\PosReceiptLinker;
use App\Modules\Pos\Contracts\PosShiftInspector;
use App\Modules\Pos\Services\NullPosReceiptLinker;
use App\Modules\Pos\Services\NullPosShiftInspector;
use App\Observers\AuditObserver;
use App\Services\Accounting\CorePeriodCloseBlocker;
use App\Services\Accounting\PeriodCloseBlockerRegistry;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Fortify\Events\PasswordUpdatedViaController;
use Laravel\Fortify\Events\RecoveryCodeReplaced;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passkeys\Events\PasskeyVerified;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(PosShiftInspector::class, NullPosShiftInspector::class);
        $this->app->bind(PosReceiptLinker::class, NullPosReceiptLinker::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->registerAuditObservers();
        $this->registerSecurityAuditListener();
        $this->registerPeriodCloseBlockers();

        $trustedHosts = (array) config('app.trusted_hosts', []);

        if ($trustedHosts !== []) {
            Request::setTrustedHosts($trustedHosts);
        }
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }

    private function registerPeriodCloseBlockers(): void
    {
        $this->app->singleton(TenantContext::class);
        $this->app->singleton(PeriodCloseBlockerRegistry::class);
        app(PeriodCloseBlockerRegistry::class)->register(app(CorePeriodCloseBlocker::class));
    }

    private function registerSecurityAuditListener(): void
    {
        Event::listen([
            Login::class,
            Failed::class,
            Logout::class,
            PasswordReset::class,
            PasswordUpdatedViaController::class,
            RecoveryCodeReplaced::class,
            RecoveryCodesGenerated::class,
            TwoFactorAuthenticationChallenged::class,
            TwoFactorAuthenticationConfirmed::class,
            TwoFactorAuthenticationDisabled::class,
            TwoFactorAuthenticationEnabled::class,
            TwoFactorAuthenticationFailed::class,
            PasskeyDeleted::class,
            PasskeyRegistered::class,
            PasskeyVerified::class,
        ], SecurityAuditListener::class);
    }

    private function registerAuditObservers(): void
    {
        foreach (config('audit.models', []) as $model) {
            $model::observe(AuditObserver::class);
        }
    }
}
