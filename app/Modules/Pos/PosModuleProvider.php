<?php

namespace App\Modules\Pos;

use App\Modules\Contracts\ModuleProvider;
use App\Modules\ModuleDeploymentContext;
use App\Modules\ModuleHealthReport;
use App\Modules\ModuleStoreContext;
use App\Modules\Pos\Contracts\PosReceiptLinker;
use App\Modules\Pos\Contracts\PosShiftInspector;
use App\Modules\Pos\Services\DatabasePosReceiptLinker;
use App\Modules\Pos\Services\DatabasePosShiftInspector;

class PosModuleProvider implements ModuleProvider
{
    public function register(ModuleDeploymentContext $context): void
    {
        app()->bind(PosShiftInspector::class, DatabasePosShiftInspector::class);
        app()->bind(PosReceiptLinker::class, DatabasePosReceiptLinker::class);
    }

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
