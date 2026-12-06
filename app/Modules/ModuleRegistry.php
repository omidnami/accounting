<?php

namespace App\Modules;

use App\Modules\Contracts\ModuleProvider;
use InvalidArgumentException;

class ModuleRegistry
{
    /** @var array<string, ModuleManifest> */
    private array $manifests;

    /** @var array<string, ModuleProvider> */
    private array $providers = [];

    public function __construct()
    {
        $this->manifests = [];

        foreach ((array) config('modules.catalog', []) as $name => $config) {
            if (! is_string($name) || ! is_array($config)) {
                throw new InvalidArgumentException('Module catalog entries must be named arrays.');
            }

            $this->manifests[$name] = ModuleManifest::fromConfig($name, $config);
        }

        $this->validateDependencies();
    }

    public function get(string $name): ModuleManifest
    {
        return $this->manifests[$name] ?? throw new InvalidArgumentException("Unknown module [{$name}].");
    }

    /** @return array<string, ModuleManifest> */
    public function all(): array
    {
        return $this->manifests;
    }

    public function provider(string $name): ?ModuleProvider
    {
        $manifest = $this->get($name);

        if ($manifest->provider === null) {
            return null;
        }

        if (! isset($this->providers[$name])) {
            $provider = app($manifest->provider);

            if (! $provider instanceof ModuleProvider) {
                throw new InvalidArgumentException("Module provider [{$manifest->provider}] is invalid.");
            }

            $this->providers[$name] = $provider;
        }

        return $this->providers[$name];
    }

    private function validateDependencies(): void
    {
        foreach ($this->manifests as $code => $manifest) {
            foreach ($manifest->dependencies as $dependency) {
                if ($dependency['code'] === $code) {
                    throw new InvalidArgumentException("Module [{$code}] cannot depend on itself.");
                }

                if (! isset($this->manifests[$dependency['code']])) {
                    throw new InvalidArgumentException(
                        "Module [{$code}] depends on unknown module [{$dependency['code']}].",
                    );
                }
            }
        }

        $visiting = [];
        $visited = [];

        $visit = function (string $code) use (&$visit, &$visiting, &$visited): void {
            if (isset($visited[$code])) {
                return;
            }

            if (isset($visiting[$code])) {
                throw new InvalidArgumentException("Module dependency cycle detected at [{$code}].");
            }

            $visiting[$code] = true;

            foreach ($this->manifests[$code]->dependencies as $dependency) {
                $visit($dependency['code']);
            }

            unset($visiting[$code]);
            $visited[$code] = true;
        };

        foreach (array_keys($this->manifests) as $code) {
            $visit($code);
        }
    }
}
