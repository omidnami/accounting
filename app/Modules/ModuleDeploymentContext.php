<?php

namespace App\Modules;

final readonly class ModuleDeploymentContext
{
    /**
     * @param  array<string, mixed>  $manifest
     */
    public function __construct(
        public string $edition,
        public string $coreVersion,
        public string $moduleCode,
        public array $manifest,
    ) {}

    public static function forManifest(ModuleManifest $manifest, string $edition, string $coreVersion): self
    {
        return new self($edition, $coreVersion, $manifest->name, [
            'code' => $manifest->name,
            'label' => $manifest->label,
            'version' => $manifest->version,
            'provider' => $manifest->provider,
            'dependencies' => $manifest->dependencies,
        ]);
    }
}
