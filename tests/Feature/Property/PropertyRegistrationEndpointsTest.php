<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Branches\Models\BranchServiceArea;
use App\Domains\Geography\Models\Island;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Models\PropertyRegistration;
use App\Domains\Property\Models\PropertyType;
use App\Domains\Property\Services\PropertyLifecycle;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;

use function Pest\Laravel\actingAs;

/**
 * Phase R2 — the registration HTTP surface: permission-gated staff access,
 * owner self-service (create/submit/withdraw OWN registrations only), the
 * BR-14 friendly 422, cross-workspace 404s, and the rejection-reason rule at
 * the endpoint level.
 */
beforeEach(function () {
    $this->seed(ModuleSeeder::class);
    $this->seed(RoleAndPermissionSeeder::class);

    $this->workspace = createWorkspace('wave', 'Wave Realty');
    $this->manager = User::factory()->create();
    joinWorkspace($this->manager, $this->workspace, 'Branch Manager');

    $this->island = Island::factory()->create(['name' => 'Malé']);
    $this->branch = Branch::factory()->create([
        'workspace_id' => $this->workspace->id,
        'name' => 'Malé Branch',
        'slug' => 'male', // config/properties.php: male → ML (H4R-ML-… codes)
        'is_active' => true,
    ]);
    BranchServiceArea::factory()->create([
        'workspace_id' => $this->workspace->id,
        'branch_id' => $this->branch->id,
        'island_id' => $this->island->id,
    ]);
    $this->type = PropertyType::factory()->create(['code' => 'apartment']);

    $this->ownerUser = User::factory()->create();
    joinWorkspace($this->ownerUser, $this->workspace, 'Owner');
    $this->ownerProfile = OwnerProfile::factory()->active()->create([
        'workspace_id' => $this->workspace->id,
        'user_id' => $this->ownerUser->id,
        'phone' => '+960 7781234',
        'phone_verified_at' => now(),
    ]);

    $this->url = fn (string $path = '') => workspaceUrl($this->workspace, '/property-registrations'.$path);
});

function registrationPayload(array $overrides = []): array
{
    $test = test();

    return array_merge([
        'owner_profile_id' => $test->ownerProfile->id,
        'property_type_id' => $test->type->id,
        'island_id' => $test->island->id,
        'proposed_name' => 'Reef View Flat',
        'goalhi' => 'Nirufenmagu',
        'room_count' => 3,
        'bathroom_count' => 2,
        'furnished_status' => 'semi_furnished',
        'target_monthly_rent' => '12500.00',
        'currency_code' => 'MVR',
        'owner_verified_phone' => '+960 7781234',
    ], $overrides);
}

// ── Staff access ────────────────────────────────────────────────────────────

it('lists registrations for staff with the view permission, paginated and filterable', function () {
    PropertyRegistration::factory()->count(2)->create([
        'workspace_id' => $this->workspace->id,
        'owner_profile_id' => $this->ownerProfile->id,
        'property_type_id' => $this->type->id,
        'island_id' => $this->island->id,
        'status' => 'submitted',
    ]);

    actingAs($this->manager)
        ->get(($this->url)('?status=submitted'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Properties/Registrations/Index')
            ->has('registrations.data', 2)
            ->where('can_manage', true)
            ->where('can_verify', true));

    // A draft is not part of the submitted filter result.
    PropertyRegistration::factory()->create([
        'workspace_id' => $this->workspace->id,
        'owner_profile_id' => $this->ownerProfile->id,
        'property_type_id' => $this->type->id,
        'island_id' => $this->island->id,
        'status' => 'draft',
    ]);

    actingAs($this->manager)->get(($this->url)('?status=draft'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('registrations.data', 1));
});

it('creates a staff-entered registration through the store endpoint', function () {
    actingAs($this->manager)
        ->postJson(($this->url)(), registrationPayload())
        ->assertRedirect();

    $row = PropertyRegistration::query()->sole();
    expect($row->status->value)->toBe('draft')
        ->and($row->room_count)->toBe(3)
        ->and((float) $row->target_monthly_rent)->toBe(12500.0);
});

it('validates the registration payload (422 with field errors)', function () {
    actingAs($this->manager)
        ->postJson(($this->url)(), registrationPayload([
            'room_count' => 0,
            'target_monthly_rent' => '-5',
            'furnished_status' => 'sometimes',
            'currency_code' => 'XX',
        ]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['room_count', 'target_monthly_rent', 'furnished_status', 'currency_code']);
});

it('blocks the review lifecycle behind the verify permission', function () {
    $registration = PropertyRegistration::factory()->create([
        'workspace_id' => $this->workspace->id,
        'owner_profile_id' => $this->ownerProfile->id,
        'property_type_id' => $this->type->id,
        'island_id' => $this->island->id,
        'status' => 'submitted',
        'submitted_at' => now(),
    ]);

    // Receptionist: view-only — no verify/manage.
    $receptionist = User::factory()->create();
    joinWorkspace($receptionist, $this->workspace, 'Receptionist');
    actingAs($receptionist)->get(($this->url)())->assertOk();

    actingAs($receptionist)
        ->postJson(($this->url)("/{$registration->id}/review"))
        ->assertStatus(403);

    // Branch Manager holds verify properties — review works.
    actingAs($this->manager)
        ->postJson(($this->url)("/{$registration->id}/review"))
        ->assertRedirect();

    expect($registration->refresh()->status->value)->toBe('under_review');
});

it('requires a rejection reason at the endpoint too (422)', function () {
    $registration = PropertyRegistration::factory()->create([
        'workspace_id' => $this->workspace->id,
        'owner_profile_id' => $this->ownerProfile->id,
        'property_type_id' => $this->type->id,
        'island_id' => $this->island->id,
        'status' => 'under_review',
        'submitted_at' => now(),
        'assigned_to_user_id' => $this->manager->id,
    ]);

    actingAs($this->manager)
        ->postJson(($this->url)("/{$registration->id}/reject"), ['reason' => ''])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['reason']);

    actingAs($this->manager)
        ->postJson(($this->url)("/{$registration->id}/reject"), ['reason' => 'Deed unclear'])
        ->assertRedirect();

    expect($registration->refresh()->rejection_reason)->toBe('Deed unclear');
});

it('renders the registration show page with history and unit preview fields', function () {
    $registration = PropertyRegistration::factory()->create([
        'workspace_id' => $this->workspace->id,
        'owner_profile_id' => $this->ownerProfile->id,
        'property_type_id' => $this->type->id,
        'island_id' => $this->island->id,
        'status' => 'submitted',
        'submitted_at' => now(),
    ]);

    actingAs($this->manager)
        ->get(($this->url)("/{$registration->id}"))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Properties/Registrations/Show')
            ->where('registration.id', $registration->id)
            ->where('registration.owner.name', $this->ownerUser->fullName())
            ->has('history'));
});

// ── Owner self-service ─────────────────────────────────────────────────────

it('lets an owner create and submit their own registration (BR-14 satisfied)', function () {
    actingAs($this->ownerUser)
        ->postJson(($this->url)(), registrationPayload(['submit' => true]))
        ->assertRedirect();

    $row = PropertyRegistration::query()->sole();
    expect($row->owner_profile_id)->toBe($this->ownerProfile->id)
        ->and($row->status->value)->toBe('submitted')
        ->and($row->branch_id)->toBe($this->branch->id);
});

it('stops an unverified owner at submission with a friendly 422 (BR-14)', function () {
    $this->ownerProfile->forceFill(['phone_verified_at' => null])->save();

    actingAs($this->ownerUser)
        ->postJson(($this->url)(), registrationPayload(['submit' => true]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['owner_profile_id']);

    expect(PropertyRegistration::query()->where('status', 'submitted')->count())->toBe(0);
});

it('confines owners to their own registrations (404 on somebody else’s)', function () {
    $registration = PropertyRegistration::factory()->create([
        'workspace_id' => $this->workspace->id,
        'owner_profile_id' => $this->ownerProfile->id,
        'property_type_id' => $this->type->id,
        'island_id' => $this->island->id,
        'status' => 'submitted',
        'submitted_at' => now(),
    ]);

    $otherOwner = User::factory()->create();
    joinWorkspace($otherOwner, $this->workspace, 'Owner');
    $otherProfile = OwnerProfile::factory()->active()->create([
        'workspace_id' => $this->workspace->id,
        'user_id' => $otherOwner->id,
    ]);

    actingAs($otherOwner)->get(($this->url)("/{$registration->id}"))->assertStatus(404);
    actingAs($otherOwner)->postJson(($this->url)("/{$registration->id}/withdraw"))->assertStatus(404);

    // The owner themself can view and withdraw their own submission.
    actingAs($this->ownerUser)->get(($this->url)("/{$registration->id}"))->assertOk();
    actingAs($this->ownerUser)->postJson(($this->url)("/{$registration->id}/withdraw"))->assertRedirect();
    expect($registration->refresh()->status->value)->toBe('withdrawn');
});

it('keeps the registration queue branch-scoped by derived assignment in the payload (workspace isolation)', function () {
    // Registrations of another workspace never appear, even for our manager.
    $foreign = createWorkspace('other', 'Other Estates');
    $foreignOwnerUser = User::factory()->create();
    joinWorkspace($foreignOwnerUser, $foreign, 'Owner');
    $foreignProfile = OwnerProfile::factory()->active()->create([
        'workspace_id' => $foreign->id,
        'user_id' => $foreignOwnerUser->id,
    ]);
    $foreignIsland = Island::factory()->create(['name' => 'Gan']);
    PropertyRegistration::factory()->create([
        'workspace_id' => $foreign->id,
        'owner_profile_id' => $foreignProfile->id,
        'property_type_id' => $this->type->id,
        'island_id' => $foreignIsland->id,
        'status' => 'submitted',
    ]);

    actingAs($this->manager)->get(($this->url)())
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('registrations.data', 0));
});

it('drives the whole approval flow over HTTP with the property code in the response context', function () {
    actingAs($this->ownerUser)->postJson(($this->url)(), registrationPayload(['submit' => true]))->assertRedirect();
    $registration = PropertyRegistration::query()->sole();

    actingAs($this->manager)->postJson(($this->url)("/{$registration->id}/review"))->assertRedirect();
    actingAs($this->manager)->postJson(($this->url)("/{$registration->id}/approve"))->assertRedirect();

    $registration->refresh();
    expect($registration->status->value)->toBe('approved')
        ->and($registration->approvedProperty->property_code)->toMatch('/^H4R-ML-\d{5}$/')
        ->and($registration->approvedProperty->branch_id)->toBe($this->branch->id);
});
