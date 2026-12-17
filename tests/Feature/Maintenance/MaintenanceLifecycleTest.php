<?php

use App\Domains\Maintenance\Enums\MaintenanceCategory;
use App\Domains\Maintenance\Enums\MaintenancePriority;
use App\Domains\Maintenance\Enums\MaintenanceStatus;
use App\Domains\Maintenance\Exceptions\InvalidMaintenanceTransition;
use App\Domains\Maintenance\Exceptions\MaintenanceNotReportable;
use App\Domains\Maintenance\Exceptions\MaintenanceReporterNotAllowed;
use App\Domains\Maintenance\Models\MaintenanceRequest;
use App\Domains\Maintenance\Models\MaintenanceStatusHistory;
use App\Domains\Maintenance\Models\MaintenanceUpdate;
use App\Domains\Maintenance\Services\MaintenanceLifecycle;
use App\Domains\Notifications\Notifications\MaintenanceSubmittedNotification;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Notification::fake();
    $this->ctx = maintenanceContext();
    $this->lifecycle = app(MaintenanceLifecycle::class);
});

it('submits a client-reported request with the active lease context and the property branch (BR-80/81)', function () {
    $request = $this->lifecycle->submit(
        $this->ctx['property'],
        $this->ctx['client']->user,
        maintenanceRequestAttrs(),
    );

    expect($request->refresh()->status)->toBe(MaintenanceStatus::Submitted)
        ->and($request->property_id)->toBe($this->ctx['property']->id)
        ->and($request->branch_id)->toBe($this->ctx['property']->branch_id)
        ->and($request->lease_id)->toBe($this->ctx['lease']->id)
        ->and($request->reported_by_user_id)->toBe($this->ctx['client']->user->id)
        ->and($request->category)->toBe(MaintenanceCategory::Plumbing)
        ->and($request->priority)->toBe(MaintenancePriority::Normal)
        // Portal visibility flags default to visible on both sides.
        ->and($request->is_owner_visible)->toBeTrue()
        ->and($request->is_client_visible)->toBeTrue()
        // BR-86: the submission is audited on the maintenance_request alias.
        ->and(DB::table('activity_log')->where('subject_type', 'maintenance_request')->where('subject_id', $request->id)->exists())->toBeTrue();
});

it('notifies the branch staff and the owner on submission (BR-81/FR-38), excluding the reporter', function () {
    $ownerUser = $this->ctx['ownerProfile']->user;
    $reporter = $this->ctx['client']->user;

    $request = $this->lifecycle->submit($this->ctx['property'], $reporter, maintenanceRequestAttrs());

    Notification::assertSentTo($ownerUser, MaintenanceSubmittedNotification::class);
    Notification::assertSentTo($this->ctx['staff'], MaintenanceSubmittedNotification::class);
    // The reporter does not get told about their own report.
    Notification::assertNotSentTo($reporter, MaintenanceSubmittedNotification::class);
});

it('walks the ST-07 happy path: submitted → triaged → assigned → in_progress → resolved → closed', function () {
    $request = $this->lifecycle->submit($this->ctx['property'], $this->ctx['client']->user, maintenanceRequestAttrs());

    $this->lifecycle->triage($request, $this->ctx['staff'], 'Confirmed with the tenant; plumber scheduled.');
    $this->lifecycle->assign($request, $this->ctx['staff'], $this->ctx['staff'], 'Assigned to the maintenance specialist.');
    $this->lifecycle->progress($request, $this->ctx['staff'], 'Plumber visited; replacement valve ordered.', 'public');
    $this->lifecycle->resolve($request, $this->ctx['staff'], 'Valve replaced; leak stopped; area dried.');
    $this->lifecycle->close($request->refresh(), $this->ctx['client']->user);

    $request->refresh();
    expect($request->status)->toBe(MaintenanceStatus::Closed)
        ->and($request->triaged_at)->not->toBeNull()
        ->and($request->assigned_to_user_id)->toBe($this->ctx['staff']->id)
        ->and($request->resolved_at)->not->toBeNull()
        ->and($request->closed_at)->not->toBeNull()
        ->and($request->resolution_notes)->toContain('Valve replaced');

    // One history row per move — the submission itself opens the walk.
    $history = MaintenanceStatusHistory::query()->where('maintenance_request_id', $request->id)->orderBy('id')->get();
    expect($history)->toHaveCount(6)
        ->and($history->pluck('new_status')->all())->toBe([
            MaintenanceStatus::Submitted->value,
            MaintenanceStatus::Triaged->value,
            MaintenanceStatus::Assigned->value,
            MaintenanceStatus::InProgress->value,
            MaintenanceStatus::Resolved->value,
            MaintenanceStatus::Closed->value,
        ])
        ->and($history->first()->old_status)->toBeNull();
});

it('rejects illegal ST-07 transitions', function () {
    $request = $this->lifecycle->submit($this->ctx['property'], $this->ctx['client']->user, maintenanceRequestAttrs());

    // submitted → assigned is not a transition (must triage first).
    expect(fn () => $this->lifecycle->assign($request, $this->ctx['staff'], $this->ctx['staff']))
        ->toThrow(InvalidMaintenanceTransition::class);

    // A resolved request cannot take more progress updates.
    $this->lifecycle->triage($request, $this->ctx['staff']);
    $this->lifecycle->assign($request, $this->ctx['staff'], $this->ctx['staff']);
    $this->lifecycle->progress($request, $this->ctx['staff'], 'Work started.');
    $this->lifecycle->resolve($request, $this->ctx['staff'], 'Fixed.');

    expect(fn () => $this->lifecycle->progress($request->refresh(), $this->ctx['staff'], 'More work.'))
        ->toThrow(InvalidMaintenanceTransition::class);
});

it('reopens a resolved request back to in_progress', function () {
    $request = $this->lifecycle->submit($this->ctx['property'], $this->ctx['client']->user, maintenanceRequestAttrs());
    $this->lifecycle->triage($request, $this->ctx['staff']);
    $this->lifecycle->assign($request, $this->ctx['staff'], $this->ctx['staff']);
    $this->lifecycle->progress($request, $this->ctx['staff'], 'Work started.');
    $this->lifecycle->resolve($request, $this->ctx['staff'], 'Fixed.');

    $this->lifecycle->reopen($request->refresh(), $this->ctx['client']->user, 'The leak came back overnight.');

    expect($request->refresh()->status)->toBe(MaintenanceStatus::InProgress)
        ->and(MaintenanceUpdate::query()->where('maintenance_request_id', $request->id)->where('body', 'like', '%came back%')->exists())->toBeTrue();
});

it('requires the reporter (or managing staff) to confirm the close', function () {
    $request = $this->lifecycle->submit($this->ctx['property'], $this->ctx['client']->user, maintenanceRequestAttrs());
    $this->lifecycle->triage($request, $this->ctx['staff']);
    $this->lifecycle->assign($request, $this->ctx['staff'], $this->ctx['staff']);
    $this->lifecycle->progress($request, $this->ctx['staff'], 'Work started.');
    $this->lifecycle->resolve($request, $this->ctx['staff'], 'Fixed.');

    // A random third-party user may not confirm the close.
    $outsider = User::factory()->create();
    expect(fn () => $this->lifecycle->close($request->refresh(), $outsider))
        ->toThrow(MaintenanceNotReportable::class);

    // The reporter confirms.
    $this->lifecycle->close($request->refresh(), $this->ctx['client']->user);
    expect($request->refresh()->status)->toBe(MaintenanceStatus::Closed);
});

it('cancels only from submitted or triaged, with a mandatory reason', function () {
    $request = $this->lifecycle->submit($this->ctx['property'], $this->ctx['client']->user, maintenanceRequestAttrs());

    expect(fn () => $this->lifecycle->cancel($request, $this->ctx['staff'], '   '))
        ->toThrow(ValidationException::class);

    $this->lifecycle->cancel($request->refresh(), $this->ctx['staff'], 'Duplicate of an earlier report.');

    expect($request->refresh()->status)->toBe(MaintenanceStatus::Cancelled)
        ->and(MaintenanceStatusHistory::query()->where('maintenance_request_id', $request->id)->latest('id')->first()->reason)->toBe('Duplicate of an earlier report.');

    // cancelled is terminal.
    expect(fn () => $this->lifecycle->triage($request->refresh(), $this->ctx['staff']))
        ->toThrow(InvalidMaintenanceTransition::class);
});

it('refuses submission when the client holds no active lease on the property (BR-80)', function () {
    $otherClient = ClientProfile::factory()->active()->inWorkspace($this->ctx['workspace'])->createOne(['phone_verified_at' => now()]);

    expect(fn () => $this->lifecycle->submit($this->ctx['property'], $otherClient->user, maintenanceRequestAttrs()))
        ->toThrow(MaintenanceReporterNotAllowed::class);
});

it('lets an owner report on their own property and staff on anyone\'s behalf (BR-80)', function () {
    $ownerUser = $this->ctx['ownerProfile']->user;
    $ownerRequest = $this->lifecycle->submit($this->ctx['property'], $ownerUser, maintenanceRequestAttrs([
        'title' => 'Roof tile loose',
    ]));
    expect($ownerRequest->refresh()->reported_by_user_id)->toBe($ownerUser->id)
        // No client lease context for an owner report.
        ->and($ownerRequest->lease_id)->toBeNull();

    $staffRequest = $this->lifecycle->submit($this->ctx['property'], $this->ctx['staff'], maintenanceRequestAttrs([
        'title' => 'Reported during inspection',
    ]));
    expect($staffRequest->refresh()->status)->toBe(MaintenanceStatus::Submitted);
});

it('derives the request branch from the property (BR-81) and refuses foreign submissions', function () {
    $foreignWorkspace = createWorkspace('other-'.strtolower((string) Str::random(6)));
    $foreignProperty = Property::factory()->inWorkspace($foreignWorkspace)->createOne();

    expect(fn () => $this->lifecycle->submit($foreignProperty, $this->ctx['client']->user, maintenanceRequestAttrs()))
        ->toThrow(MaintenanceReporterNotAllowed::class);
});

it('keeps the updates timeline append-only with created_at only', function () {
    $request = $this->lifecycle->submit($this->ctx['property'], $this->ctx['client']->user, maintenanceRequestAttrs());
    $this->lifecycle->triage($request, $this->ctx['staff'], 'Queued for the plumber.');
    $this->lifecycle->assign($request, $this->ctx['staff'], $this->ctx['staff']);
    $this->lifecycle->progress($request, $this->ctx['staff'], 'Valve ordered.');

    $columns = collect(DB::select('PRAGMA table_info(maintenance_updates)'))->pluck('name');
    expect($columns)->toContain('body', 'visibility', 'author_user_id')
        ->not->toContain('updated_at');

    $update = MaintenanceUpdate::query()->where('maintenance_request_id', $request->id)->orderBy('id')->first();
    expect(fn () => $update->forceFill(['body' => 'tampered'])->save())
        ->toThrow(RuntimeException::class);
});

it('is workspace-scoped with the composite child-FK anchor', function () {
    $request = $this->lifecycle->submit($this->ctx['property'], $this->ctx['client']->user, maintenanceRequestAttrs());

    // The (workspace_id, id) anchor exists at the DB level.
    $indexes = collect(DB::select('PRAGMA index_list(maintenance_requests)'))
        ->filter(fn ($row) => (bool) $row->unique);
    $anchored = $indexes->contains(function ($row) {
        $cols = collect(DB::select("PRAGMA index_info({$row->name})"))->pluck('name');

        return $cols->all() === ['workspace_id', 'id'];
    });
    expect($anchored)->toBeTrue();

    // A second workspace's request coexists (no cross-workspace leakage
    // through the scoped context).
    $foreignWorkspace = createWorkspace('scope-'.strtolower((string) Str::random(6)));
    $foreignProperty = Property::factory()->inWorkspace($foreignWorkspace)->createOne();
    $foreignOwner = OwnerProfile::factory()->active()->inWorkspace($foreignWorkspace)->createOne();
    $foreignRequest = MaintenanceRequest::factory()->createOne([
        'workspace_id' => $foreignWorkspace->id,
        'property_id' => $foreignProperty->id,
        'reported_by_user_id' => $foreignOwner->user->id,
    ]);

    app(WorkspaceContext::class)->set($this->ctx['workspace']);
    expect(MaintenanceRequest::query()->whereKey($foreignRequest->id)->exists())->toBeFalse()
        ->and(MaintenanceRequest::query()->whereKey($request->id)->exists())->toBeTrue();
});
