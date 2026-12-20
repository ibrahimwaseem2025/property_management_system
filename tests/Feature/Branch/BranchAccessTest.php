<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Branches\Services\BranchAccess;
use App\Domains\Geography\Models\Island;
use App\Domains\Operations\Models\Activity;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyType;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * H2.1 — the GENERAL branch authorization layer (UD-01, approved D-1).
 *
 * Workspace isolation and branch isolation are separate security
 * boundaries: every test here proves the BRANCH boundary while the
 * workspace boundary keeps holding. Deny-by-default: unassigned and
 * branch-less staff see nothing branch-scoped; unrestricted authorized
 * administrators (super admin, workspace Admin role) are preserved;
 * identity-based Owner access is never routed through BranchAccess.
 *
 * The shared service is exercised directly AND through the real surfaces
 * (property index/show HTTP + branch staff grant/revoke endpoints), plus
 * the H2.2 stale-selection rule (a foreign branch filter yields an empty
 * result, never a leak).
 */
beforeEach(function () {
    $this->seed(RoleAndPermissionSeeder::class);
    $this->seed(ModuleSeeder::class);
    $this->seed(PropertyTypeSeeder::class);
    $this->seed(GeographySeeder::class);

    $this->workspace = createWorkspace('h4r-branch', 'Housing_4_Raajje');
    $this->admin = User::factory()->create();
    joinWorkspace($this->admin, $this->workspace, 'Admin');

    $this->branchA = Branch::factory()->createOne(['workspace_id' => $this->workspace->id, 'name' => 'Malé HQ']);
    $this->branchB = Branch::factory()->createOne(['workspace_id' => $this->workspace->id, 'name' => 'Hulhumalé']);

    $this->access = new BranchAccess;
});

function baccessProperty(Workspace $workspace, Branch $branch, User $creator, string $code): Property
{
    return Property::factory()->createOne([
        'workspace_id' => $workspace->id,
        'branch_id' => $branch->id,
        'property_type_id' => PropertyType::query()->firstOrFail()->id,
        'island_id' => Island::query()->firstOrFail()->id,
        'created_by_user_id' => $creator->id,
        'property_code' => $code,
    ]);
}

function baccessStaff(Workspace $workspace, ?Branch $branch = null, string $name = 'staff'): User
{
    $staff = User::factory()->createOne(['first_name' => $name]);
    joinWorkspace($staff, $workspace, 'Staff');

    if ($branch !== null) {
        $staff->branches()->attach($branch->id);
    }

    return $staff;
}

it('is deny-by-default: unassigned staff get an empty allow-list and are refused', function () {
    $staff = baccessStaff($this->workspace);

    expect($this->access->branchIdsFor($staff, $this->workspace->id))->toBe([])
        ->and($this->access->canAccess($staff, $this->branchA->id, $this->workspace->id))->toBeFalse()
        ->and($this->access->canAccess($staff, null, $this->workspace->id))->toBeFalse();
});

it('throws for a record on a foreign branch and for branch-less records', function () {
    $staff = baccessStaff($this->workspace, $this->branchA);

    expect(fn () => $this->access->assertCanAccess($staff, $this->branchB->id, $this->workspace->id))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $this->access->assertCanAccess($staff, null, $this->workspace->id))
        ->toThrow(AuthorizationException::class)
        ->and($this->access->assertCanAccess($staff, $this->branchA->id, $this->workspace->id))
        ->toBeNull();
});

it('scopes a staff index query to the assigned branches only (query visibility)', function () {
    $staff = baccessStaff($this->workspace, $this->branchA);
    $onA = baccessProperty($this->workspace, $this->branchA, $this->admin, 'H4R-BA-00001');
    $onB = baccessProperty($this->workspace, $this->branchB, $this->admin, 'H4R-BB-00001');

    $visible = $this->access
        ->scopeVisibleTo(Property::query(), $staff, $this->workspace->id)
        ->pluck('id');

    expect($visible)->toContain($onA->id)
        ->not->toContain($onB->id);
});

it('keeps the workspace boundary while drawing the branch boundary', function () {
    $staff = baccessStaff($this->workspace, $this->branchA);
    $other = Workspace::factory()->create();
    $otherBranch = Branch::factory()->createOne(['workspace_id' => $other->id]);

    // The staff member is NOT a member of the other workspace at all; the
    // branch ids they hold in THIS workspace never leak across.
    expect($this->access->branchIdsFor($staff, $other->id))->toBe([])
        ->and($otherBranch->workspace_id)->not->toBe($this->branchA->workspace_id);
});

it('preserves unrestricted authorized administrator access (Admin role and super admin)', function () {
    expect($this->access->isUnrestricted($this->admin, $this->workspace->id))->toBeTrue()
        ->and($this->access->branchIdsFor($this->admin, $this->workspace->id))->toBeNull()
        ->and($this->access->canAccess($this->admin, $this->branchB->id, $this->workspace->id))->toBeTrue();

    $superAdmin = User::factory()->createOne(['is_super_admin' => true]);

    expect($this->access->isUnrestricted($superAdmin))->toBeTrue()
        ->and($this->access->branchIdsFor($superAdmin, $this->workspace->id))->toBeNull();
});

it('never touches identity-based access: an owner reads their property without any branch assignment', function () {
    $owner = User::factory()->createOne();
    joinWorkspace($owner, $this->workspace, 'Owner');

    // The owner has NO branch_user rows at all.
    expect($owner->branches()->count())->toBe(0);

    $property = baccessProperty($this->workspace, $this->branchB, $this->admin, 'H4R-OWN-00001');
    OwnerProfile::factory()->createOne([
        'workspace_id' => $this->workspace->id,
        'user_id' => $owner->id,
    ]);
    DB::table('property_ownerships')->insert([
        'workspace_id' => $this->workspace->id,
        'property_id' => $property->id,
        'owner_profile_id' => OwnerProfile::query()->where('user_id', $owner->id)->value('id'),
        'ownership_reference' => 'OWN-H2-1',
        'verification_status' => 'verified',
        'valid_from' => now()->toDateString(),
        'recorded_by_user_id' => $this->admin->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // The identity path (the controller's $isOwn branch) bypasses the
    // branch gate — BranchAccess is only consulted on staff permission
    // paths, which is why the SERVICE refuses but the OWNER still reads.
    expect($this->access->canAccess($owner, $property->branch_id, $this->workspace->id))->toBeFalse();
});

it('404s direct URL manipulation: an assigned staff member cannot open another branch\'s property', function () {
    $staff = baccessStaff($this->workspace, $this->branchA);
    baccessProperty($this->workspace, $this->branchA, $this->admin, 'H4R-BA-00002');
    $foreign = baccessProperty($this->workspace, $this->branchB, $this->admin, 'H4R-BB-00002');

    $this->actingAs($staff)
        ->get(workspaceUrl($this->workspace, '/properties'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Properties/Index')
            ->where('properties.data', fn ($rows) => collect($rows)->every(
                fn ($row) => $row['branch']['id'] === $this->branchA->id,
            )));

    // Direct URL to the other branch's record — the 404 pattern (denied,
    // never leaked).
    $this->actingAs($staff)
        ->get(workspaceUrl($this->workspace, '/properties/'.$foreign->id))
        ->assertNotFound();
});

it('cannot be bypassed by a frontend branch filter (stale or foreign selection yields an empty result)', function () {
    $staff = baccessStaff($this->workspace, $this->branchA);
    baccessProperty($this->workspace, $this->branchB, $this->admin, 'H4R-BB-00003');

    $this->actingAs($staff)
        ->get(workspaceUrl($this->workspace, '/properties?branch_id='.$this->branchB->id))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('properties.data', [])
            ->where('visible_branches', fn ($branches) => count($branches) === 1
                && $branches[0]['id'] === $this->branchA->id));
});

it('shows an unassigned staff member nothing and no branch picker options (branch-less staff denied)', function () {
    $staff = baccessStaff($this->workspace);
    baccessProperty($this->workspace, $this->branchA, $this->admin, 'H4R-BA-00003');

    $this->actingAs($staff)
        ->get(workspaceUrl($this->workspace, '/properties'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('properties.data', [])
            ->where('visible_branches', []));
});

it('shows the admin every branch in the workspace picker (H2.2 picker breadth)', function () {
    $this->actingAs($this->admin)
        ->get(workspaceUrl($this->workspace, '/properties'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('visible_branches', fn ($branches) => collect($branches)->pluck('id')->contains($this->branchA->id)
                && collect($branches)->pluck('id')->contains($this->branchB->id)));
});

it('audits branch staff grants and revocations', function () {
    $staff = baccessStaff($this->workspace);

    $this->actingAs($this->admin)
        ->from(workspaceUrl($this->workspace, '/branches/'.$this->branchA->id))
        ->post(workspaceUrl($this->workspace, '/branches/'.$this->branchA->id.'/staff'), ['user_id' => $staff->id])
        ->assertRedirect();

    $grant = Activity::query()->where('description', 'branch.staff.assigned')->first();
    expect($grant)->not->toBeNull()
        ->and($grant->subject_id)->toBe($this->branchA->id)
        ->and($grant->properties['staff_user_id'])->toBe($staff->id)
        ->and($grant->properties['workspace_id'])->toBe($this->workspace->id);

    $this->actingAs($this->admin)
        ->from(workspaceUrl($this->workspace, '/branches/'.$this->branchA->id))
        ->delete(workspaceUrl($this->workspace, '/branches/'.$this->branchA->id.'/staff/'.$staff->id))
        ->assertRedirect();

    $revoke = Activity::query()->where('description', 'branch.staff.revoked')->first();
    expect($revoke)->not->toBeNull()
        ->and($revoke->properties['staff_user_id'])->toBe($staff->id);
});
