<?php

namespace Tests\Fixtures\Modules;

use App\Modules\Contracts\ModuleProvider;
use App\Modules\ModuleDeploymentContext;
use App\Modules\ModuleHealthReport;
use App\Modules\ModuleStoreContext;

class TestModuleProvider implements ModuleProvider
{
    public function register(ModuleDeploymentContext $context): void {}

    public function boot(ModuleDeploymentContext $context): void {}

    public function install(ModuleStoreContext $context): void {}

    public function enable(ModuleStoreContext $context): void {}

    public function disable(ModuleStoreContext $context): void {}

    public function upgrade(ModuleStoreContext $context): void {}

    public function uninstall(ModuleStoreContext $context): void {}

    public function health(): ModuleHealthReport
    {
        return ModuleHealthReport::healthy();
    }
}
