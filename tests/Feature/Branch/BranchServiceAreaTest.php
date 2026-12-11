<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Branches\Models\BranchServiceArea;
use App\Domains\Geography\Models\Atoll;
use App\Domains\Geography\Models\Island;
use App\Domains\Operations\Models\Activity;
use App\Domains\Users\Models\User;
use Database\Seeders\ModuleSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

// Branch location coverage (master blueprint §2.5 branch_service_areas): the
// configurable mapping "which islands does each operational branch cover" —
// later phases use it to recommend the right branch for a property location.
// Coverage rows are workspace-owned and DATABASE-level workspace-safe: a
// composite FK (workspace_id, branch_id) → branches(workspace_id, id) makes a
// row pointing at another workspace's branch physically impossible.

beforeEach(function () {
    $this->seed(RoleAndPermissionSeeder::class);
    // Seed the module registry so the `module:branch` route gate resolves.
    $this->seed(ModuleSeeder::class);

    $this->workspace = createWorkspace('h4r', 'Housing_4_Raajje');
    $this->admin = User::factory()->create();
    joinWorkspace($this->admin, $this->workspace, 'Admin');

    $this->branch = Branch::factory()->create([
        'workspace_id' => $this->workspace->id,
        'name' => 'Malé Branch',
        'slug' => 'male',
    ]);

    $this->atoll = Atoll::factory()->create(['name' => 'Kaafu', 'code' => 'K']);
    $this->island = Island::factory()->create(['atoll_id' => $this->atoll->id, 'name' => 'Malé']);
});

it('requires authentication', function () {
    $this->get(workspaceUrl($this->workspace, "/branches/{$this->branch->id}/service-areas"))
        ->assertRedirect('/login');

    $this->post(workspaceUrl($this->workspace, "/branches/{$this->branch->id}/service-areas"), ['island_id' => $this->island->id])
        ->assertRedirect('/login');
});

it('forbids a member without the manage permission', function () {
    $member = User::factory()->create();
    joinWorkspace($member, $this->workspace, 'User');

    $this->actingAs($member)
        ->post(workspaceUrl($this->workspace, "/branches/{$this->branch->id}/service-areas"), ['island_id' => $this->island->id])
        ->assertForbidden();

    expect(BranchServiceArea::query()->count())->toBe(0);
});

it('forbids a non-member entirely (ResolveWorkspace already 403s)', function () {
    $outsider = User::factory()->create();

    $this->actingAs($outsider)
        ->get(workspaceUrl($this->workspace, "/branches/{$this->branch->id}/service-areas"))
        ->assertForbidden();
});

it('lists the islands a branch covers', function () {
    BranchServiceArea::factory()->create([
        'workspace_id' => $this->workspace->id,
        'branch_id' => $this->branch->id,
        'island_id' => $this->island->id,
    ]);

    $this->actingAs($this->admin)
        ->getJson(workspaceUrl($this->workspace, "/branches/{$this->branch->id}/service-areas"))
        ->assertOk()
        ->assertJson(fn ($json) => $json
            ->has('service_areas', 1)
            ->where('service_areas.0.island_id', $this->island->id)
            ->where('service_areas.0.island', 'Malé')
            ->where('service_areas.0.atoll', 'Kaafu')
            ->where('service_areas.0.atoll_code', 'K')
        );
});

it('attaches an island to a branch', function () {
    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, "/branches/{$this->branch->id}/service-areas"), ['island_id' => $this->island->id])
        ->assertRedirect()
        ->assertSessionHas('success');

    expect(DB::table('branch_service_areas')
        ->where('workspace_id', $this->workspace->id)
        ->where('branch_id', $this->branch->id)
        ->where('island_id', $this->island->id)
        ->exists())->toBeTrue();
});

it('rejects an unknown island', function () {
    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, "/branches/{$this->branch->id}/service-areas"), ['island_id' => 99999])
        ->assertSessionHasErrors('island_id');

    expect(BranchServiceArea::query()->count())->toBe(0);
});

it('rejects attaching an inactive island', function () {
    $retired = Island::factory()->create(['atoll_id' => $this->atoll->id, 'name' => 'Retired', 'is_active' => false]);

    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, "/branches/{$this->branch->id}/service-areas"), ['island_id' => $retired->id])
        ->assertSessionHasErrors('island_id');

    expect(BranchServiceArea::query()->count())->toBe(0);
});

it('rejects duplicate coverage of the same island by the same branch', function () {
    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, "/branches/{$this->branch->id}/service-areas"), ['island_id' => $this->island->id])
        ->assertRedirect();

    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, "/branches/{$this->branch->id}/service-areas"), ['island_id' => $this->island->id])
        ->assertSessionHasErrors('island_id');

    expect(BranchServiceArea::query()->count())->toBe(1);
});

it('allows the same island to be covered by another branch of the same workspace', function () {
    $other = Branch::factory()->create(['workspace_id' => $this->workspace->id, 'name' => 'Hulhumalé Branch', 'slug' => 'hulhumale']);

    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, "/branches/{$this->branch->id}/service-areas"), ['island_id' => $this->island->id])
        ->assertRedirect();

    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, "/branches/{$other->id}/service-areas"), ['island_id' => $this->island->id])
        ->assertRedirect();

    expect(BranchServiceArea::query()->where('island_id', $this->island->id)->count())->toBe(2);
});

it('404s when the target branch belongs to another workspace', function () {
    $otherWorkspace = createWorkspace('other-co');
    $foreign = Branch::factory()->create(['workspace_id' => $otherWorkspace->id, 'name' => 'Foreign Branch', 'slug' => 'foreign']);

    $urls = [
        workspaceUrl($otherWorkspace, "/branches/{$foreign->id}/service-areas"), // member of other workspace? No.
    ];

    // The admin is not a member of other-co at all — middleware 403s first.
    $this->actingAs($this->admin)
        ->get($urls[0])
        ->assertForbidden();

    // A super admin IS allowed into other-co, but the branch itself is fine
    // there; what must 404 is touching the foreign branch from h4r context.
    $super = makeSuperAdmin(User::factory()->create());
    $this->actingAs($super)
        ->post(workspaceUrl($this->workspace, "/branches/{$foreign->id}/service-areas"), ['island_id' => $this->island->id])
        ->assertNotFound();
});

it('enforces workspace consistency at the database level', function () {
    // A row claiming workspace A but pointing at workspace B's branch must be
    // physically impossible — the composite FK to the branches anchor
    // (workspace_id, id) rejects it before any application code can matter.
    expect(fn () => DB::table('branch_service_areas')->insert([
        'workspace_id' => createWorkspace('ws-b')->id,
        'branch_id' => $this->branch->id, // belongs to h4r, not ws-b
        'island_id' => $this->island->id,
    ]))->toThrow(QueryException::class);
});

it('removes coverage when the island is detached', function () {
    BranchServiceArea::factory()->create([
        'workspace_id' => $this->workspace->id,
        'branch_id' => $this->branch->id,
        'island_id' => $this->island->id,
    ]);

    $this->actingAs($this->admin)
        ->delete(workspaceUrl($this->workspace, "/branches/{$this->branch->id}/service-areas/{$this->island->id}"))
        ->assertRedirect()
        ->assertSessionHas('success');

    expect(BranchServiceArea::query()->count())->toBe(0);
});

it('404s when detaching an island that is not covered', function () {
    $this->actingAs($this->admin)
        ->delete(workspaceUrl($this->workspace, "/branches/{$this->branch->id}/service-areas/{$this->island->id}"))
        ->assertNotFound();
});

it('cascades coverage rows when the branch or the island is deleted', function () {
    $area = BranchServiceArea::factory()->create([
        'workspace_id' => $this->workspace->id,
        'branch_id' => $this->branch->id,
        'island_id' => $this->island->id,
    ]);

    $this->island->delete();
    expect(BranchServiceArea::query()->count())->toBe(0);

    $area = BranchServiceArea::factory()->create([
        'workspace_id' => $this->workspace->id,
        'branch_id' => $this->branch->id,
        'island_id' => Island::factory()->create(['atoll_id' => $this->atoll->id])->id,
    ]);

    $this->branch->delete();
    expect(BranchServiceArea::query()->count())->toBe(0);
});

it('writes an activity log entry when coverage is attached', function () {
    $this->actingAs($this->admin)
        ->post(workspaceUrl($this->workspace, "/branches/{$this->branch->id}/service-areas"), ['island_id' => $this->island->id])
        ->assertRedirect();

    $area = BranchServiceArea::query()->firstOrFail();

    expect(Activity::query()
        ->where('log_name', 'branch_service_area')
        ->where('subject_type', $area->getMorphClass())
        ->where('subject_id', $area->id)
        ->where('event', 'created')
        ->exists())->toBeTrue();
});
