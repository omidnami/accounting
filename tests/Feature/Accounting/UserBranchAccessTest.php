<?php

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Store;
use App\Models\User;
use App\Services\Branches\BranchContextService;
use Database\Seeders\StoreSeeder;
use Inertia\Testing\AssertableInertia as Assert;

function userBranchAccessContext(): array
{
    app(StoreSeeder::class)->run();
    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $default = $store->defaultBranch()->firstOrFail();
    $second = Branch::query()->create([
        'store_id' => $store->id,
        'code' => 'SECOND',
        'name' => 'شعبه دوم',
        'is_default' => false,
        'is_active' => true,
    ]);
    $third = Branch::query()->create([
        'store_id' => $store->id,
        'code' => 'THIRD',
        'name' => 'شعبه سوم',
        'is_default' => false,
        'is_active' => true,
    ]);
    $manager = User::factory()->create(['role' => UserRole::Manager]);

    return compact('store', 'default', 'second', 'third', 'manager');
}

it('assigns an accountant to primary and allowed branches', function () {
    $context = userBranchAccessContext();

    $this->actingAs($context['manager'])
        ->post(route('users.store'), [
            'name' => 'حسابدار چندشعبه',
            'email' => 'multi-accountant@example.com',
            'role' => 'accountant',
            'branch_id' => $context['default']->id,
            'allowed_branch_ids' => [$context['second']->id],
            'password' => 'Secure-Pass-123',
            'password_confirmation' => 'Secure-Pass-123',
            'version' => 0,
        ])
        ->assertRedirect(route('users.index'))
        ->assertSessionHasNoErrors();

    $accountant = User::query()
        ->where('email', 'multi-accountant@example.com')
        ->firstOrFail();

    expect($accountant->branch_id)->toBe($context['default']->id)
        ->and($accountant->allowedBranches()->pluck('branches.id')->map(fn ($id): int => (int) $id)->sort()->values()->all())
        ->toBe(collect([$context['default']->id, $context['second']->id])->sort()->values()->all());

    $this->actingAs($accountant)
        ->patch(route('branches.switch'), ['branch_id' => $context['second']->id])
        ->assertRedirect(route('dashboard'));

    $this->actingAs($accountant)
        ->patch(route('branches.switch'), ['branch_id' => $context['third']->id])
        ->assertForbidden();

    $this->actingAs($accountant)
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('branch_context.current.id', $context['second']->id)
            ->where('branch_context.can_switch', true)
            ->has('branch_context.branches', 2));
});

it('requires a primary branch for non-manager roles', function () {
    $context = userBranchAccessContext();

    $this->actingAs($context['manager'])
        ->post(route('users.store'), [
            'name' => 'صندوق‌دار بدون شعبه',
            'email' => 'cashier-without-branch@example.com',
            'role' => 'cashier',
            'password' => 'Secure-Pass-123',
            'password_confirmation' => 'Secure-Pass-123',
            'version' => 0,
        ])
        ->assertSessionHasErrors('branch_id');

    expect(User::query()->where('email', 'cashier-without-branch@example.com')->exists())->toBeFalse();
});

it('lets managers exist without a primary branch and see all active branches', function () {
    $context = userBranchAccessContext();
    $manager = User::factory()->create([
        'role' => UserRole::Manager,
        'branch_id' => null,
    ]);

    expect(app(BranchContextService::class)->allowedBranches($manager, $context['store']))
        ->toHaveCount(3)
        ->and(app(BranchContextService::class)->active($manager, $context['store'])->id)
        ->toBe($context['default']->id);
});

it('lets a viewer switch only among allowed branches', function () {
    $context = userBranchAccessContext();
    $viewer = User::factory()->create([
        'role' => UserRole::Viewer,
        'branch_id' => $context['default']->id,
    ]);
    $viewer->allowedBranches()->sync([
        $context['default']->id,
        $context['second']->id,
    ]);

    $this->actingAs($viewer)
        ->patch(route('branches.switch'), ['branch_id' => $context['second']->id])
        ->assertRedirect(route('dashboard'));

    $this->actingAs($viewer)
        ->patch(route('branches.switch'), ['branch_id' => $context['third']->id])
        ->assertForbidden();
});
