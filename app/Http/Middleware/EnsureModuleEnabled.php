<?php

namespace App\Http\Middleware;

use App\Models\Store;
use App\Modules\ModuleManager;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureModuleEnabled
{
    public function __construct(
        private readonly ModuleManager $modules,
    ) {}

    public function handle(Request $request, Closure $next, string $module): Response
    {
        $store = Store::query()->where('code', 'MAIN')->first();

        if ($store === null || ! $this->modules->enabled($module, $store)) {
            abort(403, 'این ماژول برای فروشگاه فعال نیست.');
        }

        return $next($request);
    }
}
