<?php

namespace App\Modules;

final readonly class ModuleHealthReport
{
    public function __construct(
        public bool $healthy,
        public string $message = 'ok',
    ) {}

    public static function healthy(): self
    {
        return new self(true);
    }

    public static function unhealthy(string $message): self
    {
        return new self(false, $message);
    }
}
