<?php

namespace App\Http\Controllers;

use App\Http\Requests\PartyImportRequest;
use App\Models\PartyRole;
use App\Models\Store;
use App\Services\Parties\PartyImportService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PartyImportController extends Controller
{
    public function create(Request $request): Response
    {
        abort_unless($request->user()?->canManageParties(), 403);

        $store = $this->mainStore();

        return Inertia::render('parties/Import', [
            'roleOptions' => PartyRole::query()
                ->where('is_active', true)
                ->where(function ($query) use ($store): void {
                    $query->whereNull('store_id')->orWhere('store_id', $store->id);
                })
                ->orderBy('code')
                ->get(['code', 'name'])
                ->map(fn (PartyRole $role): array => [
                    'code' => $role->code,
                    'name' => $role->name,
                ])
                ->values(),
        ]);
    }

    public function preview(
        PartyImportRequest $request,
        PartyImportService $imports,
    ): JsonResponse {
        try {
            $analysis = $imports->preview($request->file('file'), $this->mainStore());
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['file' => $exception->getMessage()]);
        }

        return response()->json($analysis);
    }

    public function store(
        PartyImportRequest $request,
        PartyImportService $imports,
    ): RedirectResponse {
        try {
            $count = $imports->import(
                $request->file('file'),
                $this->mainStore(),
                $request->user(),
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['file' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "{$count} طرف‌حساب با موفقیت وارد شد.",
        ]);

        return to_route('parties.index');
    }

    private function mainStore(): Store
    {
        return Store::query()->where('code', 'MAIN')->firstOrFail();
    }
}
