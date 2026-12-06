<?php

namespace App\Modules;

use App\Models\Store;
use DomainException;

class ModuleGuard
{
    public function __construct(
        private readonly ModuleManager $modules,
    ) {}

    public function requireEnabled(Store $store, string $module): void
    {
        if (! $this->modules->enabled($module, $store)) {
            throw new DomainException("MODULE_DISABLED: {$module}");
        }
    }

    public function requireDeployed(string $module): void
    {
        $this->modules->catalog()[$module]
            ?? throw new DomainException("MODULE_NOT_ALLOWLISTED: {$module}");
    }
}
