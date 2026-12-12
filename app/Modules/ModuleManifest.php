<?php

namespace App\Modules;

use App\Modules\Contracts\ModuleProvider;
use InvalidArgumentException;

final readonly class ModuleManifest
{
    /**
     * @param  array<int, string>  $profiles
     * @param  array<int, array{code: string, constraint: string}>  $dependencies
     * @param  array<int, array<string, mixed>>  $permissions
     * @param  array<int, array<string, mixed>>  $ui
     * @param  array<int, array<string, mixed>>  $menuItems
     * @param  array<int, string>  $migrations
     * @param  array{listeners: array<int, string>, jobs: array<int, string>, schedules: array<int, string>}  $events
     * @param  array<string, mixed>  $settingsSchema
     */
    public function __construct(
        public string $name,
        public string $label,
        public string $version,
        public array $profiles,
        public ?string $provider,
        public bool $isCore,
        public array $dependencies,
        public array $permissions,
        public array $ui,
        public array $menuItems,
        public array $migrations,
        public array $events,
        public array $settingsSchema,
    ) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(string $code, array $config): self
    {
        if (preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)*$/', $code) !== 1) {
            throw new InvalidArgumentException("Module code [{$code}] is invalid.");
        }

        $label = $config['label'] ?? null;
        $version = $config['version'] ?? null;
        $profiles = $config['profiles'] ?? [];
        $provider = $config['provider'] ?? null;
        $isCore = (bool) ($config['is_core'] ?? false);

        if (! is_string($label) || $label === '') {
            throw new InvalidArgumentException("Module [{$code}] requires a label.");
        }

        if (! is_string($version) || preg_match('/^\d+\.\d+\.\d+$/', $version) !== 1) {
            throw new InvalidArgumentException("Module [{$code}] requires a SemVer version.");
        }

        if (! is_array($profiles)) {
            throw new InvalidArgumentException("Module [{$code}] profiles must be an array.");
        }

        if ($provider !== null && ! is_string($provider)) {
            throw new InvalidArgumentException("Module [{$code}] provider must be a class name or null.");
        }

        if ($provider !== null
            && (! class_exists($provider) || ! is_subclass_of($provider, ModuleProvider::class))) {
            throw new InvalidArgumentException("Module [{$code}] provider is not an approved module provider.");
        }

        if (! $isCore && $provider === null) {
            throw new InvalidArgumentException("Optional module [{$code}] requires a provider.");
        }

        $dependencies = self::dependencies($code, $config['dependencies'] ?? []);
        $permissions = self::items($code, $config['permissions'] ?? [], 'permissions');
        $ui = self::items($code, $config['ui'] ?? [], 'ui');
        $menuItems = self::items($code, $config['menu_items'] ?? [], 'menu_items');

        if ($isCore) {
            $menuItems = [
                ...$menuItems,
                ...self::items($code, config('core_menu.items', []), 'core_menu.items'),
            ];
        }

        $migrations = self::stringList($code, $config['migrations'] ?? [], 'migrations');

        $events = $config['events'] ?? [];
        if (! is_array($events)) {
            throw new InvalidArgumentException("Module [{$code}] events must be an array.");
        }

        $settingsSchema = $config['settings_schema'] ?? [];
        if (! is_array($settingsSchema)) {
            throw new InvalidArgumentException("Module [{$code}] settings_schema must be an array.");
        }

        return new self(
            $code,
            $label,
            $version,
            array_values(array_map('strval', $profiles)),
            $provider,
            $isCore,
            $dependencies,
            $permissions,
            $ui,
            $menuItems,
            $migrations,
            [
                'listeners' => self::stringList($code, $events['listeners'] ?? [], 'events.listeners'),
                'jobs' => self::stringList($code, $events['jobs'] ?? [], 'events.jobs'),
                'schedules' => self::stringList($code, $events['schedules'] ?? [], 'events.schedules'),
            ],
            $settingsSchema,
        );
    }

    public function manifestHash(): string
    {
        return hash('sha256', json_encode([
            'code' => $this->name,
            'label' => $this->label,
            'version' => $this->version,
            'profiles' => $this->profiles,
            'provider' => $this->provider,
            'is_core' => $this->isCore,
            'dependencies' => $this->dependencies,
            'permissions' => $this->permissions,
            'ui' => $this->ui,
            'menu_items' => $this->menuItems,
            'migrations' => $this->migrations,
            'events' => $this->events,
            'settings_schema' => $this->settingsSchema,
        ], JSON_THROW_ON_ERROR));
    }

    public static function satisfies(
        string $constraint,
        string $version,
    ): bool {
        $constraint = trim($constraint);
        $version = trim($version);

        if ($constraint === '' || $constraint === '*' || $constraint === '^'.$version) {
            return true;
        }

        if (str_starts_with($constraint, '^')) {
            $base = substr($constraint, 1);

            return explode('.', $version)[0] === explode('.', $base)[0];
        }

        return version_compare($version, $constraint, '>=');
    }

    /**
     * @return array<int, array{code: string, constraint: string}>
     */
    private static function dependencies(string $code, mixed $dependencies): array
    {
        if (! is_array($dependencies)) {
            throw new InvalidArgumentException("Module [{$code}] dependencies must be an array.");
        }

        return array_map(function (mixed $dependency) use ($code): array {
            if (! is_array($dependency)
                || ! is_string($dependency['code'] ?? null)
                || preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)*$/', $dependency['code']) !== 1
                || ! is_string($dependency['constraint'] ?? null)
                || $dependency['constraint'] === '') {
                throw new InvalidArgumentException("Module [{$code}] dependency entry is invalid.");
            }

            return [
                'code' => $dependency['code'],
                'constraint' => $dependency['constraint'],
            ];
        }, array_values($dependencies));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function items(string $code, mixed $items, string $field): array
    {
        if (! is_array($items)) {
            throw new InvalidArgumentException("Module [{$code}] {$field} must be an array.");
        }

        foreach ($items as $item) {
            if (! is_array($item)) {
                throw new InvalidArgumentException("Module [{$code}] {$field} entries must be arrays.");
            }
        }

        return array_values($items);
    }

    /**
     * @return array<int, string>
     */
    private static function stringList(string $code, mixed $values, string $field): array
    {
        if (! is_array($values)) {
            throw new InvalidArgumentException("Module [{$code}] {$field} must be an array.");
        }

        foreach ($values as $value) {
            if (! is_string($value) || $value === '') {
                throw new InvalidArgumentException("Module [{$code}] {$field} must contain strings.");
            }
        }

        return array_values($values);
    }
}
