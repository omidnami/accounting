<?php

namespace App\Modules;

use App\Models\Store;
use App\Models\User;

final readonly class ModuleStoreContext
{
    /**
     * @param  array<string, mixed>  $settings
     */
    public function __construct(
        public Store $store,
        public ModuleManifest $manifest,
        public array $settings,
        public ?User $actor,
        public string $operation,
    ) {}
}
