<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Maintenance\Models\MaintenanceCost;
use App\Domains\Maintenance\Models\MaintenanceRequest;
use App\Domains\Maintenance\Models\MaintenanceStatusHistory;
use App\Domains\Maintenance\Services\MaintenanceLifecycle;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Support\Events\ResourceChanged;
use Illuminate\Support\Facades\Event;

/**
 * W5 — the maintenance HTTP surface (05-MAINTENANCE-HTTP.md §G matrix):
 * branch-scoped staff reads (UD-01 via BranchAccess), the ST-07 lifecycle
 * over HTTP with business failures mapped to 422, four-eyes cost approval,
 * the BR-80 identity portal, and the BR-82 privacy payloads.
 */
beforeEach(function () {
    Notification::fake();

    $this->ctx = maintenanceContext();
    $this->workspace = $this->ctx['workspace'];
    $this->branchA = $this->ctx['branch'];
    $this->property = $this->ctx['property'];
    $this->staff = $this->ctx['staff'];
    $this->manager = $this->ctx['manager'];
    $this->client = $this->ctx['client']->user;
    $this->ownerUser = $this->ctx['ownerProfile']->user;

    // The workspace-mounted routes require membership (ResolveWorkspace):
    // the portal parties join with their portal roles — the BR-80 identity
    // gates stay profile-based, never role-based.
    joinWorkspace($this->client, $this->workspace, 'Client');
    joinWorkspace($this->ownerUser, $this->workspace, 'Owner');

    $this->admin = User::factory()->create();
    joinWorkspace($this->admin, $this->workspace, 'Admin');

    $this->receptionist = User::factory()->create();
    grantRoleOnWorkspace($this->receptionist, 'Receptionist', $this->workspace);
    $this->branchA->users()->syncWithoutDetaching([$this->receptionist->id]);

    $this->lifecycle = app(MaintenanceLifecycle::class);

    $this->url = fn (string $path = '') => workspaceUrl($this->workspace, '/maintenance-requests'.$path);
    $this->portalUrl = fn (string $path = '') => workspaceUrl($this->workspace, '/my/maintenance-requests'.$path);
    $this->costUrl = fn (string $path = '') => workspaceUrl($this->workspace, '/maintenance-costs'.$path);
});

function h35BranchProperty(Workspace $workspace, Branch $branch): Property
{
    return Property::factory()->inWorkspace($workspace)->createOne(['branch_id' => $branch->id]);
}

function h35Submit(MaintenanceLifecycle $lifecycle, Property $property, User $reporter, array $overrides = []): MaintenanceRequest
{
    return $lifecycle->submit($property, $reporter, maintenanceRequestAttrs($overrides));
}

/**
 * Walk a request to a named ST-07 state through the real lifecycle.
 */
function h35WalkTo(MaintenanceLifecycle $lifecycle, MaintenanceRequest $request, User $staff, string $state): MaintenanceRequest
{
    $lifecycle->triage($request, $staff);
    $lifecycle->assign($request, $staff, $staff);

    if ($state === 'in_progress') {
        $lifecycle->progress($request, $staff, 'Work started.');
    }

    if ($state === 'resolved') {
        $lifecycle->progress($request, $staff, 'Work started.');
        $lifecycle->resolve($request, $staff, 'Fixed.');
    }

    return $request->refresh();
}

// ── Staff index/show ─────────────────────────────────────────────────────

it('redirects a guest away from the staff index', function () {
    $this->get(($this->url)())->assertRedirect();
});

it('refuses the staff index without a maintenance permission', function () {
    $outsider = User::factory()->create();
    joinWorkspace($outsider, $this->workspace, 'Client');

    $this->actingAs($outsider)->get(($this->url)())->assertForbidden();
});

it('lists maintenance requests with pagination and filters', function () {
    h35Submit($this->lifecycle, $this->property, $this->client, ['title' => 'Sink leaking badly']);
    h35Submit($this->lifecycle, $this->property, $this->client, ['title' => 'Window cracked']);

    $this->actingAs($this->staff)->get(($this->url)())
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Maintenance/Index', false)
            ->has('requests.data', 2)
            ->where('requests.data.0.property.id', $this->property->id)
            ->where('can_manage', true)
            ->where('can_record_costs', true));

    $this->actingAs($this->staff)->get(($this->url)('?q=sink'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('requests.data', 1)
            ->where('requests.data.0.title', 'Sink leaking badly'));

    $this->actingAs($this->staff)->get(($this->url)('?status=resolved'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('requests.data', 0));

    // The Receptionist reads (matrix R) but cannot manage.
    $this->actingAs($this->receptionist)->get(($this->url)())
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('requests.data', 2)
            ->where('can_manage', false)
            ->where('can_record_costs', false));
});

it('shows nothing to an unassigned staff member (deny-by-default branch allow-list)', function () {
    h35Submit($this->lifecycle, $this->property, $this->client);

    $unassigned = User::factory()->create();
    joinWorkspace($unassigned, $this->workspace, 'Staff');

    $this->actingAs($unassigned)->get(($this->url)())
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('requests.data', []));
});

it('scopes the staff index to the assigned branches and never leaks via the branch filter', function () {
    $branchB = Branch::factory()->createOne(['workspace_id' => $this->workspace->id, 'name' => 'Hulhumalé']);
    $propertyB = h35BranchProperty($this->workspace, $branchB);

    h35Submit($this->lifecycle, $this->property, $this->client, ['title' => 'Branch A sink']);
    h35Submit($this->lifecycle, $propertyB, $this->staff, ['title' => 'Branch B aircon']);

    $this->actingAs($this->staff)->get(($this->url)())
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('requests.data', 1)
            ->where('requests.data.0.branch.id', $this->branchA->id));

    // A foreign branch filter cannot widen the allow-list.
    $this->actingAs($this->staff)->get(($this->url)('?branch_id='.$branchB->id))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('requests.data', []));

    // The unrestricted admin sees both branches.
    $this->actingAs($this->admin)->get(($this->url)())
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('requests.data', 2));
});

it('404s a foreign-workspace request on show', function () {
    $foreign = createWorkspace('foreign-maint');
    $foreignStaff = User::factory()->create();
    joinWorkspace($foreignStaff, $foreign, 'Staff');
    $foreignBranch = Branch::factory()->createOne(['workspace_id' => $foreign->id]);
    $foreignProperty = h35BranchProperty($foreign, $foreignBranch);
    $foreignRequest = h35Submit($this->lifecycle, $foreignProperty, $foreignStaff);

    $this->actingAs($this->staff)->get(($this->url)("/{$foreignRequest->id}"))->assertNotFound();
});

it('404s a cross-branch request for restricted staff but serves the unrestricted admin', function () {
    $branchB = Branch::factory()->createOne(['workspace_id' => $this->workspace->id, 'name' => 'Hulhumalé']);
    $propertyB = h35BranchProperty($this->workspace, $branchB);
    $request = h35Submit($this->lifecycle, $propertyB, $this->staff);

    $this->actingAs($this->staff)->get(($this->url)("/{$request->id}"))->assertNotFound();

    $this->actingAs($this->admin)->get(($this->url)("/{$request->id}"))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Maintenance/Show', false)
            ->where('request.id', $request->id)
            ->where('request.branch.id', $branchB->id));
});

// ── Submit (BR-80 reporter role, BR-81 branch derivation) ────────────────

it('submits a request over the staff lane and derives the branch from the property (BR-81)', function () {
    $this->actingAs($this->staff)->post(($this->url)(), [
        'property_id' => $this->property->id,
        'category' => 'plumbing',
        'priority' => 'high',
        'title' => 'Kitchen sink leaking',
        'description' => 'Water everywhere.',
    ])->assertRedirect();

    $request = MaintenanceRequest::query()->where('title', 'Kitchen sink leaking')->sole();

    expect($request->status->value)->toBe('submitted')
        ->and($request->branch_id)->toBe($this->property->branch_id)
        ->and($request->reported_by_user_id)->toBe($this->staff->id)
        ->and(MaintenanceStatusHistory::query()->where('maintenance_request_id', $request->id)->count())->toBe(1);
});

it('submits a client-reported request over the portal lane with the lease context (BR-80)', function () {
    $this->actingAs($this->client)->post(($this->portalUrl)(), [
        'property_id' => $this->property->id,
        'category' => 'electrical',
        'title' => 'Socket sparks',
        'description' => 'The kitchen socket sparks when used.',
    ])->assertRedirect();

    $request = MaintenanceRequest::query()->where('title', 'Socket sparks')->sole();

    expect($request->reported_by_user_id)->toBe($this->client->id)
        ->and($request->lease_id)->toBe($this->ctx['lease']->id)
        ->and($request->branch_id)->toBe($this->property->branch_id);
});

it('validates the submission payload', function () {
    $this->actingAs($this->staff)->post(($this->url)(), [
        'property_id' => $this->property->id,
        'category' => 'spaceship',
        'title' => 'x',
        'description' => 'y',
    ])->assertSessionHasErrors('category');

    $this->actingAs($this->staff)->post(($this->url)(), [
        'property_id' => $this->property->id,
        'category' => 'plumbing',
    ])->assertSessionHasErrors(['title', 'description']);
});

it('refuses a portal user with no relationship to the property with a 422 (BR-80)', function () {
    $stranger = ClientProfile::factory()->active()->inWorkspace($this->workspace)->createOne(['phone_verified_at' => now()]);
    joinWorkspace($stranger->user, $this->workspace, 'Client');

    $this->actingAs($stranger->user)->post(($this->portalUrl)(), [
        'property_id' => $this->property->id,
        'category' => 'plumbing',
        'title' => 'Not my flat',
        'description' => 'Should be refused as a business rule.',
    ])->assertSessionHasErrors('property_id');
});

// ── Lifecycle transitions ────────────────────────────────────────────────

it('walks triage → assign → progress → resolve over HTTP with history rows', function () {
    $request = h35Submit($this->lifecycle, $this->property, $this->client);
    $base = ($this->url)("/{$request->id}");

    $this->actingAs($this->staff)->post($base.'/triage', ['note' => 'Confirmed with the tenant.'])->assertRedirect();
    $this->actingAs($this->staff)->post($base.'/assign', ['assignee_user_id' => $this->staff->id, 'note' => 'Take it.'])->assertRedirect();
    $this->actingAs($this->staff)->post($base.'/progress', ['body' => 'Valve ordered.', 'visibility' => 'public'])->assertRedirect();
    $this->actingAs($this->staff)->post($base.'/resolve', ['resolution_notes' => 'Valve replaced; leak stopped.'])->assertRedirect();

    $request->refresh();

    expect($request->status->value)->toBe('resolved')
        ->and($request->assigned_to_user_id)->toBe($this->staff->id)
        ->and($request->resolution_notes)->toContain('Valve replaced')
        // submission + the four HTTP moves
        ->and(MaintenanceStatusHistory::query()->where('maintenance_request_id', $request->id)->count())->toBe(5)
        // triage note + assign note + progress body (resolve had no body)
        ->and($request->updates()->count())->toBe(3);
});

it('maps illegal ST-07 transitions to a 422, never a 500', function () {
    $request = h35Submit($this->lifecycle, $this->property, $this->client);
    $base = ($this->url)("/{$request->id}");

    $this->actingAs($this->staff)->post($base.'/progress', ['body' => 'Too early.'])
        ->assertSessionHasErrors('status');

    $this->actingAs($this->staff)->post($base.'/resolve', ['resolution_notes' => 'Nothing was done.'])
        ->assertSessionHasErrors('status');

    expect($request->refresh()->status->value)->toBe('submitted');
});

it('requires the action payloads: progress body, resolution notes, cancel reason, reopen body', function () {
    $request = h35Submit($this->lifecycle, $this->property, $this->client);
    $base = ($this->url)("/{$request->id}");

    $this->actingAs($this->staff)->post($base.'/progress', [])->assertSessionHasErrors('body');
    $this->actingAs($this->staff)->post($base.'/resolve', [])->assertSessionHasErrors('resolution_notes');
    $this->actingAs($this->staff)->post($base.'/cancel', [])->assertSessionHasErrors('reason');
    $this->actingAs($this->staff)->post($base.'/reopen', [])->assertSessionHasErrors('body');
});

it('cancels a submitted request with an internal reason update', function () {
    $request = h35Submit($this->lifecycle, $this->property, $this->client);

    $this->actingAs($this->staff)->post(($this->url)("/{$request->id}/cancel"), ['reason' => 'Duplicate report.'])
        ->assertRedirect();

    $request->refresh();

    expect($request->status->value)->toBe('cancelled')
        ->and($request->updates()->where('visibility', 'internal')->count())->toBe(1)
        ->and(MaintenanceStatusHistory::query()->where('maintenance_request_id', $request->id)->where('new_status', 'cancelled')->count())->toBe(1);
});

it('denies the manage surface to a read-only staff member (404 pattern)', function () {
    $request = h35Submit($this->lifecycle, $this->property, $this->client);
    $base = ($this->url)("/{$request->id}");

    // The Receptionist can read…
    $this->actingAs($this->receptionist)->get($base)->assertOk();

    // …but cannot operate.
    $this->actingAs($this->receptionist)->post($base.'/triage', [])->assertNotFound();
    $this->actingAs($this->receptionist)->post($base.'/assign', ['assignee_user_id' => $this->staff->id])->assertNotFound();
    $this->actingAs($this->receptionist)->post($base.'/progress', ['body' => 'x'])->assertNotFound();
    $this->actingAs($this->receptionist)->post($base.'/resolve', ['resolution_notes' => 'x'])->assertNotFound();
    $this->actingAs($this->receptionist)->post($base.'/cancel', ['reason' => 'x'])->assertNotFound();
    $this->actingAs($this->receptionist)->post($base.'/visibility', ['is_owner_visible' => true, 'is_client_visible' => true])->assertNotFound();
});

it('refuses to assign a portal-profile user (not staff standing)', function () {
    $request = h35Submit($this->lifecycle, $this->property, $this->client);
    $this->lifecycle->triage($request, $this->staff);

    // A user with a PORTAL PROFILE in the workspace is a party, not staff
    // (MaintenanceLifecycle::isStaffUser) — the workspace role is not what
    // the service gate reads.
    $portalUser = ClientProfile::factory()->active()->inWorkspace($this->workspace)->createOne(['phone_verified_at' => now()]);
    joinWorkspace($portalUser->user, $this->workspace, 'Client');

    $this->actingAs($this->staff)->post(($this->url)("/{$request->id}/assign"), ['assignee_user_id' => $portalUser->user->id])
        ->assertSessionHasErrors('assignee');
});

it('flips the portal visibility flags (staff only) and refuses the portal (404 pattern)', function () {
    $request = h35Submit($this->lifecycle, $this->property, $this->client);
    $base = ($this->url)("/{$request->id}");

    $this->actingAs($this->staff)->post($base.'/visibility', ['is_owner_visible' => false, 'is_client_visible' => true])
        ->assertRedirect();

    expect($request->refresh()->is_owner_visible)->toBeFalse()
        ->and($request->is_client_visible)->toBeTrue();

    $this->actingAs($this->client)->post($base.'/visibility', ['is_owner_visible' => true, 'is_client_visible' => true])
        ->assertNotFound();
});

// ── BR-82 privacy ────────────────────────────────────────────────────────

it('shows staff every update including internal ones', function () {
    $request = h35WalkTo($this->lifecycle, h35Submit($this->lifecycle, $this->property, $this->client), $this->staff, 'assigned');

    $base = ($this->url)("/{$request->id}");
    $this->actingAs($this->staff)->post($base.'/progress', ['body' => 'Plumber scheduled.', 'visibility' => 'public'])->assertRedirect();
    $this->actingAs($this->staff)->post($base.'/progress', ['body' => 'Owner asked us to keep the cost quiet.', 'visibility' => 'internal'])->assertRedirect();

    $this->actingAs($this->staff)->get($base)
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('updates', 2)
            ->where('updates.0.visibility', 'public')
            ->where('updates.1.visibility', 'internal'));
});

it('never exposes internal updates or cost/assignee internals in a portal payload (BR-82)', function () {
    $request = h35WalkTo($this->lifecycle, h35Submit($this->lifecycle, $this->property, $this->client), $this->staff, 'assigned');

    $base = ($this->url)("/{$request->id}");
    $this->actingAs($this->staff)->post($base.'/progress', ['body' => 'Plumber scheduled.', 'visibility' => 'public'])->assertRedirect();
    $this->actingAs($this->staff)->post($base.'/progress', ['body' => 'Owner asked us to keep the cost quiet.', 'visibility' => 'internal'])->assertRedirect();
    $this->actingAs($this->staff)->post($base.'/costs', ['amount' => '900.00', 'description' => 'Valve + labour'])->assertRedirect();

    $this->actingAs($this->client)->get(($this->portalUrl)("/{$request->id}"))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Maintenance/ClientShow', false)
            ->has('updates', 1)
            ->where('updates.0.body', 'Plumber scheduled.')
            ->missing('updates.0.visibility')
            ->missing('updates.0.author_user_id')
            ->missing('costs')
            ->missing('request.assigned_to')
            ->missing('request.is_owner_visible')
            ->missing('request.is_client_visible'));
});

it('hides a request from the owner audience when is_owner_visible is false (BR-82)', function () {
    $request = h35Submit($this->lifecycle, $this->property, $this->client);

    $this->actingAs($this->staff)->post(($this->url)("/{$request->id}/visibility"), ['is_owner_visible' => false, 'is_client_visible' => true])
        ->assertRedirect();

    $this->actingAs($this->ownerUser)->get(($this->portalUrl)())->assertOk()
        ->assertInertia(fn ($page) => $page->where('requests.data', []));

    $this->actingAs($this->ownerUser)->get(($this->portalUrl)("/{$request->id}"))->assertNotFound();

    // The client audience still flows.
    $this->actingAs($this->client)->get(($this->portalUrl)())->assertOk()
        ->assertInertia(fn ($page) => $page->has('requests.data', 1));

    $this->actingAs($this->client)->get(($this->portalUrl)("/{$request->id}"))->assertOk();
});

// ── Costs (four-eyes) ────────────────────────────────────────────────────

it('records a cost and enforces the four-eyes approval (UD-06)', function () {
    $request = h35Submit($this->lifecycle, $this->property, $this->client);
    $store = ($this->url)("/{$request->id}/costs");

    $this->actingAs($this->staff)->post($store, ['amount' => 0, 'description' => 'Parts'])
        ->assertSessionHasErrors('amount');

    $this->actingAs($this->receptionist)->post($store, ['amount' => '10.00', 'description' => 'No permission'])
        ->assertNotFound();

    $this->actingAs($this->staff)->post($store, ['amount' => '1500.00', 'description' => 'Plumber parts', 'vendor' => 'FixCo', 'reference' => 'INV-1'])
        ->assertRedirect();

    $cost = MaintenanceCost::query()->where('maintenance_request_id', $request->id)->sole();

    expect($cost->recorded_by_user_id)->toBe($this->staff->id)
        ->and($cost->amount)->toBe('1500.00')
        ->and($cost->approved_at)->toBeNull();

    // Self-approval → 422 (four-eyes lives in the service).
    $this->actingAs($this->staff)->post(($this->costUrl)("/{$cost->id}/approve"))
        ->assertSessionHasErrors('cost');

    // A different staff member approves → stamped.
    $this->actingAs($this->manager)->post(($this->costUrl)("/{$cost->id}/approve"))
        ->assertRedirect();

    expect($cost->refresh()->approved_by_user_id)->toBe($this->manager->id)
        ->and($cost->approved_at)->not->toBeNull();

    // Already approved → 422.
    $this->actingAs($this->admin)->post(($this->costUrl)("/{$cost->id}/approve"))
        ->assertSessionHasErrors('cost');
});

it('denies cross-branch cost operations for restricted staff', function () {
    $branchB = Branch::factory()->createOne(['workspace_id' => $this->workspace->id, 'name' => 'Hulhumalé']);
    $propertyB = h35BranchProperty($this->workspace, $branchB);
    $request = h35Submit($this->lifecycle, $propertyB, $this->staff);

    // The restricted staff member cannot even record on the foreign branch.
    $this->actingAs($this->staff)->post(($this->url)("/{$request->id}/costs"), ['amount' => '100.00', 'description' => 'x'])
        ->assertNotFound();

    $this->actingAs($this->admin)->post(($this->url)("/{$request->id}/costs"), ['amount' => '100.00', 'description' => 'Branch B parts'])
        ->assertRedirect();

    $cost = MaintenanceCost::query()->where('maintenance_request_id', $request->id)->sole();

    $this->actingAs($this->staff)->post(($this->costUrl)("/{$cost->id}/approve"))->assertNotFound();

    // A super admin is branch-unrestricted AND a different actor than the
    // recorder → the four-eyes stamp lands.
    $approver = makeSuperAdmin(User::factory()->create());
    $this->actingAs($approver)->post(($this->costUrl)("/{$cost->id}/approve"))->assertRedirect();

    expect($cost->refresh()->approved_by_user_id)->toBe($approver->id);
});

// ── Portal actions ───────────────────────────────────────────────────────

it('lists only the portal party\'s own rows', function () {
    $own = h35Submit($this->lifecycle, $this->property, $this->client, ['title' => 'My own report']);
    h35Submit($this->lifecycle, $this->property, $this->staff, ['title' => 'Staff raised']);

    $this->actingAs($this->client)->get(($this->portalUrl)())
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Maintenance/ClientIndex', false)
            ->has('requests.data', 1)
            ->where('requests.data.0.id', $own->id));

    // The owner is a portal party of BOTH rows on their property.
    $this->actingAs($this->ownerUser)->get(($this->portalUrl)())
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('requests.data', 2));
});

it('404s a portal show for a non-party', function () {
    $request = h35Submit($this->lifecycle, $this->property, $this->client);

    $stranger = ClientProfile::factory()->active()->inWorkspace($this->workspace)->createOne(['phone_verified_at' => now()]);
    joinWorkspace($stranger->user, $this->workspace, 'Client');

    $this->actingAs($stranger->user)->get(($this->portalUrl)("/{$request->id}"))->assertNotFound();
});

it('lets the reporter confirm the close over the portal and refuses a non-reporter party (422)', function () {
    $request = h35WalkTo($this->lifecycle, h35Submit($this->lifecycle, $this->property, $this->client), $this->staff, 'resolved');
    $close = ($this->portalUrl)("/{$request->id}/close");

    // The owner IS a portal party but not the reporter — the service
    // refuses the confirm (UC-17) as a business rule → 422.
    $this->actingAs($this->ownerUser)->post($close)->assertSessionHasErrors('status');

    $this->actingAs($this->client)->post($close)->assertRedirect();

    expect($request->refresh()->status->value)->toBe('closed');
});

it('lets the reporter reopen a resolved request over the portal', function () {
    $request = h35WalkTo($this->lifecycle, h35Submit($this->lifecycle, $this->property, $this->client), $this->staff, 'resolved');

    $this->actingAs($this->client)->post(($this->portalUrl)("/{$request->id}/reopen"), ['body' => 'The leak came back overnight.'])
        ->assertRedirect();

    expect($request->refresh()->status->value)->toBe('in_progress')
        ->and($request->resolution_notes)->toBeNull();

    // The reopen body is mandatory.
    $other = h35WalkTo($this->lifecycle, h35Submit($this->lifecycle, $this->property, $this->client), $this->staff, 'resolved');
    $this->actingAs($this->client)->post(($this->portalUrl)("/{$other->id}/reopen"), [])
        ->assertSessionHasErrors('body');
});

it('404s a portal reopen for a non-party (OPEN caveat enforced at the controller)', function () {
    $request = h35WalkTo($this->lifecycle, h35Submit($this->lifecycle, $this->property, $this->client), $this->staff, 'resolved');

    $stranger = ClientProfile::factory()->active()->inWorkspace($this->workspace)->createOne(['phone_verified_at' => now()]);
    joinWorkspace($stranger->user, $this->workspace, 'Client');

    $this->actingAs($stranger->user)->post(($this->portalUrl)("/{$request->id}/reopen"), ['body' => 'Reopen it.'])
        ->assertNotFound();

    expect($request->refresh()->status->value)->toBe('resolved');
});

// ── Broadcasts ───────────────────────────────────────────────────────────

it('broadcasts ResourceChanged on maintenance mutations', function () {
    Event::fake([ResourceChanged::class]);

    $this->actingAs($this->staff)->post(($this->url)(), [
        'property_id' => $this->property->id,
        'category' => 'plumbing',
        'title' => 'Broadcast me',
        'description' => 'The broadcast test submission.',
    ])->assertRedirect();

    Event::assertDispatched(ResourceChanged::class,
        fn (ResourceChanged $e) => $e->resource === 'maintenance' && $e->action === 'created');

    $request = MaintenanceRequest::query()->where('title', 'Broadcast me')->sole();

    $this->actingAs($this->staff)->post(($this->url)("/{$request->id}/triage"))->assertRedirect();

    Event::assertDispatched(ResourceChanged::class,
        fn (ResourceChanged $e) => $e->resource === 'maintenance'
            && $e->action === 'updated'
            && $e->id === $request->id
            && $e->workspaceId === $this->workspace->id);
});
