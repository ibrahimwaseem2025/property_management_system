<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Modules\Models\Module;
use App\Domains\Operations\Models\Activity;
use App\Domains\Users\Models\User;
use Database\Seeders\ModuleSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed(RoleAndPermissionSeeder::class);
    // Seed the module registry so the `module:branch` route gate + Log
    // feature resolve.
    $this->seed(ModuleSeeder::class);

    $this->workspace = createWorkspace('h4r', 'Housing_4_Raajje');
    $this->admin = User::factory()->create();
    joinWorkspace($this->admin, $this->workspace, 'Admin');
});

it('requires authentication', function () {
    $this->get(workspaceUrl($this->workspace, '/branches'))->assertRedirect('/login');
});

it('lists branches with stats for a workspace member', function () {
    Branch::factory()->count(2)->create(['workspace_id' => $this->workspace->id]);

    $this->actingAs($this->admin)
        ->get(workspaceUrl($this->workspace, '/branches'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Branches/Index')
            ->has('branches.data', 2)
            ->has('stats')
            ->where('can_manage', true));
});

it('creates a branch with an auto-generated workspace-unique slug', function () {
    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, '/branches'), [
            'name' => 'Malé Branch',
            'address' => 'Boduthakurufaanu Magu, Malé',
        ])
        ->assertRedirect();

    $branch = Branch::query()->where('workspace_id', $this->workspace->id)->firstOrFail();

    expect($branch->name)->toBe('Malé Branch')
        ->and($branch->slug)->toBe('male-branch')
        ->and($branch->is_active)->toBeTrue()
        ->and($branch->manager_id)->toBeNull();
});

it('rejects a duplicate branch name within the workspace', function () {
    Branch::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Malé Branch']);

    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, '/branches'), ['name' => 'Malé Branch'])
        ->assertSessionHasErrors('name');

    // …but the same name in a DIFFERENT workspace is fine (uniqueness is
    // per-workspace). A super admin creates it there without membership.
    $other = createWorkspace('other-co');
    $super = makeSuperAdmin(User::factory()->create());

    $this->actingAs($super)
        ->post(workspaceUrl($other, '/branches'), ['name' => 'Malé Branch'])
        ->assertRedirect();

    expect(Branch::query()->where('workspace_id', $other->id)->where('name', 'Malé Branch')->exists())->toBeTrue();
});

it('uniquifies slugs when two different names collapse to the same slug', function () {
    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, '/branches'), ['name' => 'Malé Branch'])
        ->assertRedirect();
    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, '/branches'), ['name' => 'MALE BRANCH'])
        ->assertRedirect();

    $slugs = Branch::query()->where('workspace_id', $this->workspace->id)->orderBy('id')->pluck('slug')->all();

    expect($slugs)->toBe(['male-branch', 'male-branch-2']);
});

it('updates a branch but keeps the slug immutable', function () {
    $branch = Branch::factory()->create(['workspace_id' => $this->workspace->id, 'slug' => 'fixed']);

    $this->actingAs($this->admin)
        ->put(workspaceUrl($this->workspace, "/branches/{$branch->id}"), [
            'name' => 'Renamed Branch',
            'address' => 'New address',
        ])
        ->assertRedirect();

    expect($branch->fresh()->name)->toBe('Renamed Branch')
        ->and($branch->fresh()->address)->toBe('New address')
        ->and($branch->fresh()->slug)->toBe('fixed');
});

it('archives and re-activates a branch', function () {
    $branch = Branch::factory()->create(['workspace_id' => $this->workspace->id]);

    $this->actingAs($this->admin)
        ->patch(workspaceUrl($this->workspace, "/branches/{$branch->id}/archive"))
        ->assertRedirect();
    expect($branch->fresh()->is_active)->toBeFalse();

    $this->actingAs($this->admin)
        ->patch(workspaceUrl($this->workspace, "/branches/{$branch->id}/activate"))
        ->assertRedirect();
    expect($branch->fresh()->is_active)->toBeTrue();
});

it('deletes a branch and cascades its staff assignments', function () {
    $branch = Branch::factory()->create(['workspace_id' => $this->workspace->id]);
    $staff = User::factory()->create();
    joinWorkspace($staff, $this->workspace, 'User');
    $branch->users()->attach($staff->id);

    $this->actingAs($this->admin)
        ->delete(workspaceUrl($this->workspace, "/branches/{$branch->id}"))
        ->assertRedirect();

    expect(Branch::query()->find($branch->id))->toBeNull()
        ->and(DB::table('branch_user')->where('branch_id', $branch->id)->count())->toBe(0);
});

it('lets an editor manage branches', function () {
    $editor = User::factory()->create();
    joinWorkspace($editor, $this->workspace, 'Editor');

    $this->actingAs($editor)
        ->post(workspaceUrl($this->workspace, '/branches'), ['name' => 'Editor Branch'])
        ->assertRedirect();

    expect(Branch::query()->where('workspace_id', $this->workspace->id)->where('name', 'Editor Branch')->exists())->toBeTrue();
});

it('lets a plain member view but not manage branches', function () {
    $member = User::factory()->create();
    joinWorkspace($member, $this->workspace, 'User');

    $this->actingAs($member)
        ->get(workspaceUrl($this->workspace, '/branches'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('can_manage', false));

    $this->actingAs($member)
        ->post(workspaceUrl($this->workspace, '/branches'), ['name' => 'Nope'])
        ->assertForbidden();

    $branch = Branch::factory()->create(['workspace_id' => $this->workspace->id]);

    $this->actingAs($member)
        ->put(workspaceUrl($this->workspace, "/branches/{$branch->id}"), ['name' => 'Nope'])
        ->assertForbidden();

    $this->actingAs($member)
        ->patch(workspaceUrl($this->workspace, "/branches/{$branch->id}/archive"))
        ->assertForbidden();
});

it('blocks non-members and isolates cross-workspace branch ids', function () {
    $branch = Branch::factory()->create(['workspace_id' => $this->workspace->id]);

    // A user who is not a member of the workspace at all — the membership
    // gate (ResolveWorkspace) rejects before any branch lookup.
    $stranger = User::factory()->create();
    $this->actingAs($stranger)
        ->get(workspaceUrl($this->workspace, '/branches'))
        ->assertForbidden();

    // A member of ANOTHER workspace — same membership gate on h4r's URLs.
    $otherMember = User::factory()->create();
    $other = createWorkspace('other-co');
    joinWorkspace($otherMember, $other, 'Admin');

    $this->actingAs($otherMember)
        ->get(workspaceUrl($this->workspace, "/branches/{$branch->id}"))
        ->assertForbidden();

    // Row-level isolation: the same branch id asked through the attacker's
    // OWN workspace URL is simply not in that workspace — the BelongsToWorkspace
    // global scope turns the binding into a 404, never a leak.
    $this->actingAs($otherMember)
        ->get(workspaceUrl($other, "/branches/{$branch->id}"))
        ->assertNotFound();

    $this->actingAs($otherMember)
        ->put(workspaceUrl($other, "/branches/{$branch->id}"), ['name' => 'Hijacked'])
        ->assertNotFound();
});

it('gives a platform super admin global branch access without membership', function () {
    $super = makeSuperAdmin(User::factory()->create());

    $this->actingAs($super)
        ->get(workspaceUrl($this->workspace, '/branches'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('can_manage', true));

    $this->actingAs($super)
        ->post(workspaceUrl($this->workspace, '/branches'), ['name' => 'Super Branch'])
        ->assertRedirect();

    expect(Branch::query()->where('workspace_id', $this->workspace->id)->where('name', 'Super Branch')->exists())->toBeTrue();
});

it('assigns and removes staff, rejecting duplicates and non-members', function () {
    $branch = Branch::factory()->create(['workspace_id' => $this->workspace->id]);
    $staff = User::factory()->create();
    joinWorkspace($staff, $this->workspace, 'User');

    // Assign a workspace member.
    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, "/branches/{$branch->id}/staff"), ['user_id' => $staff->id])
        ->assertRedirect();
    expect($branch->fresh()->users()->whereKey($staff->id)->exists())->toBeTrue();

    // Duplicate assignment is rejected with the friendly message.
    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, "/branches/{$branch->id}/staff"), ['user_id' => $staff->id])
        ->assertSessionHasErrors('user_id');

    // A user who exists but belongs to another workspace is rejected.
    $outsider = User::factory()->create();
    $other = createWorkspace('elsewhere');
    joinWorkspace($outsider, $other, 'User');

    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, "/branches/{$branch->id}/staff"), ['user_id' => $outsider->id])
        ->assertSessionHasErrors('user_id');

    // Removal works.
    $this->actingAs($this->admin)
        ->delete(workspaceUrl($this->workspace, "/branches/{$branch->id}/staff/{$staff->id}"))
        ->assertRedirect();
    expect($branch->fresh()->users()->whereKey($staff->id)->exists())->toBeFalse();
});

it('sets and clears a branch manager, keeping the manager on staff', function () {
    $branch = Branch::factory()->create(['workspace_id' => $this->workspace->id]);
    $manager = User::factory()->create();
    joinWorkspace($manager, $this->workspace, 'Editor');

    // Assigning a manager who is not on the pivot auto-attaches them.
    $this->actingAs($this->admin)
        ->patch(workspaceUrl($this->workspace, "/branches/{$branch->id}/manager"), ['manager_id' => $manager->id])
        ->assertRedirect();

    expect($branch->fresh()->manager_id)->toBe($manager->id)
        ->and($branch->users()->whereKey($manager->id)->exists())->toBeTrue();

    // Clearing the manager nulls the column but keeps them as staff.
    $this->actingAs($this->admin)
        ->patch(workspaceUrl($this->workspace, "/branches/{$branch->id}/manager"), ['manager_id' => null])
        ->assertRedirect();

    expect($branch->fresh()->manager_id)->toBeNull()
        ->and($branch->users()->whereKey($manager->id)->exists())->toBeTrue();
});

it('refuses to remove a staff member who is the branch manager', function () {
    $branch = Branch::factory()->create(['workspace_id' => $this->workspace->id]);
    $manager = User::factory()->create();
    joinWorkspace($manager, $this->workspace, 'Editor');
    $branch->users()->attach($manager->id);
    $branch->update(['manager_id' => $manager->id]);

    $this->actingAs($this->admin)
        ->delete(workspaceUrl($this->workspace, "/branches/{$branch->id}/staff/{$manager->id}"))
        ->assertRedirect();

    // Still assigned, still the manager.
    expect($branch->fresh()->users()->whereKey($manager->id)->exists())->toBeTrue()
        ->and($branch->fresh()->manager_id)->toBe($manager->id);
});

it('rejects a manager who is not a member of the workspace', function () {
    $branch = Branch::factory()->create(['workspace_id' => $this->workspace->id]);
    $outsider = User::factory()->create();

    $this->actingAs($this->admin)
        ->patch(workspaceUrl($this->workspace, "/branches/{$branch->id}/manager"), ['manager_id' => $outsider->id])
        ->assertSessionHasErrors('manager_id');

    expect($branch->fresh()->manager_id)->toBeNull();
});

it('serves a live-row in the exact index row shape', function () {
    $branch = Branch::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Live Branch']);
    $staff = User::factory()->create(['first_name' => 'Aish', 'last_name' => 'Rasheed']);
    joinWorkspace($staff, $this->workspace, 'User');
    $branch->users()->attach($staff->id);

    $this->actingAs($this->admin)
        ->get(workspaceUrl($this->workspace, "/branches/{$branch->id}/live-row"))
        ->assertOk()
        ->assertJsonPath('name', 'Live Branch')
        ->assertJsonPath('staff_count', 1)
        ->assertJsonPath('manager', null);
});

it('404s the module routes when the branch module is disabled', function () {
    Module::query()->where('key', 'branch')->update(['enabled' => false]);

    $this->actingAs($this->admin)
        ->get(workspaceUrl($this->workspace, '/branches'))
        ->assertNotFound();
});

it('records an activity entry under the branch log', function () {
    $branch = Branch::factory()->create(['workspace_id' => $this->workspace->id]);

    $this->actingAs($this->admin)
        ->put(workspaceUrl($this->workspace, "/branches/{$branch->id}"), ['name' => 'Audited Branch'])
        ->assertRedirect();

    expect(Activity::query()
        ->where('log_name', 'branch')
        ->where('subject_type', 'branch')
        ->where('subject_id', $branch->id)
        ->exists())->toBeTrue();
});
