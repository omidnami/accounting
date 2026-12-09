<?php

namespace App\Http\Controllers;

use App\Enums\BranchStatus;
use App\Enums\UserRole;
use App\Http\Requests\UserManagementRequest;
use App\Models\Branch;
use App\Models\Store;
use App\Models\User;
use App\Services\Users\UserManagementService;
use App\Support\Digits;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class UserManagementController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless($request->user()?->canManageUsers(), 403);

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', Rule::enum(UserRole::class)],
        ]);
        $search = trim(Digits::toLatin((string) ($validated['search'] ?? '')));
        $role = $validated['role'] ?? null;
        $base = User::query();
        $users = (clone $base)
            ->with('branch:id,name')
            ->withCount('allowedBranches')
            ->when($search !== '', function (Builder $query) use ($search): void {
                $term = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
                $query->where(fn (Builder $query) => $query
                    ->where('name', 'like', $term)
                    ->orWhere('email', 'like', $term));
            })
            ->when($role !== null, fn (Builder $query) => $query->where('role', $role))
            ->orderBy('name')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role->value,
                'branch' => $user->branch?->name,
                'allowed_branches_count' => $user->allowed_branches_count,
                'is_active' => $user->is_active,
                'email_verified' => $user->email_verified_at !== null,
                'created_at' => $user->created_at?->toDateTimeString(),
            ]);

        return Inertia::render('users/Index', [
            'users' => $users,
            'filters' => [
                'search' => $search,
                'role' => $role,
            ],
            'summary' => [
                'total' => (clone $base)->count(),
                'managers' => (clone $base)->where('role', UserRole::Manager)->count(),
                'accountants' => (clone $base)->where('role', UserRole::Accountant)->count(),
                'operators' => (clone $base)->whereIn('role', [
                    UserRole::Cashier,
                    UserRole::Warehouse,
                ])->count(),
            ],
        ]);
    }

    public function create(Request $request): Response
    {
        abort_unless($request->user()?->canManageUsers(), 403);

        return Inertia::render('users/Form', [
            'user' => null,
            'branches' => $this->branchOptions(),
        ]);
    }

    public function store(
        UserManagementRequest $request,
        UserManagementService $users,
    ): RedirectResponse {
        try {
            $user = $users->create($this->userData($request->validated()));
        } catch (DomainException $exception) {
            throw ValidationException::withMessages([
                'user' => $exception->getMessage(),
            ]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "کاربر «{$user->name}» ایجاد شد.",
        ]);

        return to_route('users.index');
    }

    public function edit(Request $request, User $user): Response
    {
        abort_unless($request->user()?->canManageUsers(), 403);

        return Inertia::render('users/Form', [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role->value,
                'is_active' => $user->is_active,
                'version' => $user->version,
                'is_self' => (int) $user->id === (int) $request->user()->id,
                'branch_id' => $user->branch_id,
                'allowed_branch_ids' => $user->allowedBranches()->pluck('branches.id')->map(fn ($id): int => (int) $id)->all(),
            ],
            'branches' => $this->branchOptions(),
        ]);
    }

    public function update(
        UserManagementRequest $request,
        User $user,
        UserManagementService $users,
    ): RedirectResponse {
        try {
            $updated = $users->update(
                $user,
                $this->userData($request->validated()),
                $request->user(),
                $request->session()->getId(),
            );
        } catch (DomainException $exception) {
            throw ValidationException::withMessages([
                'user' => $exception->getMessage(),
            ]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "اطلاعات کاربر «{$updated->name}» ذخیره شد.",
        ]);

        return to_route('users.index');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{
     *     name: string, email: string, role: string,
     *     password: string, version: int,
     *     is_active?: bool, reset_two_factor?: bool,
     *     branch_id?: int|null, allowed_branch_ids?: array<int, int>
     * }
     */
    private function userData(array $data): array
    {
        $user = [
            'name' => (string) $data['name'],
            'email' => (string) $data['email'],
            'role' => (string) $data['role'],
            'password' => (string) ($data['password'] ?? ''),
            'version' => (int) $data['version'],
        ];

        if (array_key_exists('branch_id', $data)) {
            $user['branch_id'] = $data['branch_id'] === null ? null : (int) $data['branch_id'];
        }

        if (array_key_exists('allowed_branch_ids', $data)) {
            $user['allowed_branch_ids'] = array_map(
                fn ($id): int => (int) $id,
                (array) $data['allowed_branch_ids'],
            );
        }

        if (array_key_exists('is_active', $data)) {
            $user['is_active'] = (bool) $data['is_active'];
        }

        if (array_key_exists('reset_two_factor', $data)) {
            $user['reset_two_factor'] = (bool) $data['reset_two_factor'];
        }

        return $user;
    }

    /**
     * @return array<int, array{id: int, code: string, name: string}>
     */
    private function branchOptions(): array
    {
        return Branch::query()
            ->where('store_id', $this->mainStoreId())
            ->where('is_active', true)
            ->where('lifecycle_status', BranchStatus::Active)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get(['id', 'code', 'name'])
            ->map(fn (Branch $branch): array => [
                'id' => $branch->id,
                'code' => $branch->code,
                'name' => $branch->name,
            ])
            ->values()
            ->all();
    }

    private function mainStoreId(): int
    {
        return (int) Store::query()->where('code', 'MAIN')->value('id');
    }
}
