<?php

use App\Domains\Chat\Exceptions\MediatedConversationBlocked;
use App\Domains\Chat\Models\Conversation;
use App\Domains\Chat\Services\MediatedConversationService;
use App\Domains\Equipment\Models\Equipment;
use App\Domains\Maintenance\Services\MaintenanceLifecycle;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyOwnership;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * BR-84 / UC-18 / AC-9.3 — mediated conversations: context threads on
 * `conversations.kind='mediated'`, participants resolved from the business
 * context, ALWAYS at least one staff participant, and never a private
 * owner↔client thread. The kit chat regression (staff↔staff) stays green.
 */
beforeEach(function () {
    Notification::fake();
    $this->seed(RoleAndPermissionSeeder::class);
    config()->set('chat.enabled', true);
    config()->set('chat.connection', config('database.default'));

    $this->ctx = maintenanceContext();
    $this->workspace = $this->ctx['workspace'];
    $this->ownerUser = $this->ctx['ownerProfile']->user;
    $this->clientUser = $this->ctx['client']->user;
    $this->staffUser = $this->ctx['staff'];
    $this->service = app(MediatedConversationService::class);

    // The portal parties are workspace members (the kit store's tenancy
    // filter only lets participants from shared workspaces through).
    joinWorkspace($this->ownerUser, $this->workspace, null);
    joinWorkspace($this->clientUser, $this->workspace, null);
});

// ── Context threads (UC-18) ─────────────────────────────────────────────

it('creates a mediated thread bound to the lease context with all parties + staff (BR-84)', function () {
    $conversation = $this->service->forContext($this->ctx['lease'], $this->clientUser);

    expect($conversation->kind)->toBe('mediated')
        ->and($conversation->context_type)->toBe('lease')
        ->and((int) $conversation->context_id)->toBe($this->ctx['lease']->id)
        ->and((int) $conversation->branch_id)->toBe((int) $this->ctx['lease']->branch_id)
        // The lease's owner party + client party + the executing staff.
        ->and($conversation->users->pluck('id')->values())
        ->toContain($this->ctx['lease']->ownerProfile->user->id)
        ->toContain($this->clientUser->id)
        ->toContain($this->staffUser->id);
});

it('reuses the existing context thread instead of forking a second one', function () {
    $first = $this->service->forContext($this->ctx['lease'], $this->clientUser);
    $second = $this->service->forContext($this->ctx['lease'], $this->ownerUser);

    expect($second->id)->toBe($first->id)
        ->and(Conversation::query()->where('context_type', 'lease')->where('context_id', $this->ctx['lease']->id)->count())->toBe(1);
});

it('refuses a mediated thread when no staff participant can be resolved (BR-84)', function () {
    // A request on a branch with no staff attached, reported by its
    // owner: the participant resolution finds only portal parties —
    // refuse rather than open a staff-less thread.
    $foreignWorkspace = createWorkspace('no-staff-'.strtolower((string) Str::random(6)));
    $property = Property::factory()->inWorkspace($foreignWorkspace)->createOne();
    $ownerProfile = OwnerProfile::factory()->active()->inWorkspace($foreignWorkspace)->createOne();
    PropertyOwnership::factory()->create([
        'workspace_id' => $foreignWorkspace->id,
        'property_id' => $property->id,
        'owner_profile_id' => $ownerProfile->id,
        'ownership_percentage' => 100,
        'recorded_by_user_id' => $ownerProfile->user->id,
    ]);

    $lifecycle = app(MaintenanceLifecycle::class);
    $request = $lifecycle->submit($property, $ownerProfile->user, maintenanceRequestAttrs());

    expect(fn () => $this->service->forContext($request->refresh(), $ownerProfile->user))
        ->toThrow(MediatedConversationBlocked::class);
});

it('opens a mediated thread on a maintenance request context', function () {
    $lifecycle = app(MaintenanceLifecycle::class);
    $request = $lifecycle->submit($this->ctx['property'], $this->clientUser, maintenanceRequestAttrs());
    $lifecycle->triage($request, $this->staffUser);
    $lifecycle->assign($request, $this->staffUser, $this->staffUser);

    $conversation = $this->service->forContext($request->refresh(), $this->clientUser);

    expect($conversation->kind)->toBe('mediated')
        ->and($conversation->context_type)->toBe('maintenance_request')
        ->and($conversation->users->pluck('id')->values())
        ->toContain($this->clientUser->id)
        ->toContain($this->staffUser->id);
});

it('refuses context types outside the mediated vocabulary', function () {
    $equipment = Equipment::factory()->createOne();

    expect(fn () => $this->service->forContext($equipment, $this->staffUser))
        ->toThrow(MediatedConversationBlocked::class);
});

// ── The kit-chat guard (AC-9.3) ─────────────────────────────────────────

it('refuses a direct owner↔client chat through the kit conversation store (AC-9.3)', function () {
    $this->actingAs($this->clientUser)
        ->postJson('/chat/conversations', ['user_ids' => [$this->ownerUser->id]])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['user_ids']);
});

it('classifies a staff↔client chat as mediated but allows it (BR-84)', function () {
    $this->actingAs($this->staffUser)
        ->postJson('/chat/conversations', ['user_ids' => [$this->clientUser->id]])
        ->assertCreated();

    $conversation = Conversation::query()->where('kind', 'mediated')->latest('id')->first();
    expect($conversation)->not->toBeNull()
        ->and($conversation->users->pluck('id')->values())->toContain($this->staffUser->id)
        ->toContain($this->clientUser->id);
});

it('keeps the staff↔staff kit chat internal and unchanged (regression)', function () {
    $this->actingAs($this->staffUser)
        ->postJson('/chat/conversations', ['user_ids' => [$this->ctx['manager']->id]])
        ->assertCreated();

    $conversation = Conversation::query()->latest('id')->first();
    expect($conversation->kind)->toBe('internal')
        ->and($conversation->context_type)->toBeNull()
        ->and($conversation->users)->toHaveCount(2);
});

it('allows a staff↔staff direct chat and messaging end to end (kit regression)', function () {
    $this->actingAs($this->staffUser)
        ->postJson('/chat/conversations', ['user_ids' => [$this->ctx['manager']->id]])
        ->assertCreated();

    $conversation = Conversation::query()->latest('id')->first();

    $this->actingAs($this->ctx['manager'])
        ->postJson("/chat/conversations/{$conversation->id}/messages", ['body' => 'Echo test'])
        ->assertSuccessful();

    expect($conversation->messages()->where('body', 'Echo test')->exists())->toBeTrue();
});

// ── Participant composition rule (BR-84) ────────────────────────────────

it('refuses the composition at the service level for any external-only set', function () {
    expect(fn () => $this->service->assertStaffIncluded([$this->clientUser, $this->ownerUser]))
        ->toThrow(MediatedConversationBlocked::class);

    // Staff + externals passes.
    expect($this->service->assertStaffIncluded([$this->clientUser, $this->ownerUser, $this->staffUser]))->toBeTrue();
});
