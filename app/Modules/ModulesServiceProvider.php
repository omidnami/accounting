<?php

namespace App\Modules;

use Illuminate\Support\ServiceProvider;

class ModulesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $registry = $this->app->make(ModuleRegistry::class);
        $coreVersion = $registry->get('core')->version;

        foreach ($registry->all() as $manifest) {
            $provider = $registry->provider($manifest->name);

            if ($provider === null) {
                continue;
            }

            $provider->register(ModuleDeploymentContext::forManifest(
                $manifest,
                (string) config('app.edition', 'mvp'),
                $coreVersion,
            ));
        }
    }

    public function boot(): void
    {
        $registry = $this->app->make(ModuleRegistry::class);
        $coreVersion = $registry->get('core')->version;

        foreach ($registry->all() as $manifest) {
            $provider = $registry->provider($manifest->name);

            if ($provider === null) {
                continue;
            }

            $provider->boot(ModuleDeploymentContext::forManifest(
                $manifest,
                (string) config('app.edition', 'mvp'),
                $coreVersion,
            ));
        }
    }
}
