<?php

use App\Domains\Maintenance\Exceptions\MaintenanceNotReportable;
use App\Domains\Maintenance\Models\MaintenanceUpdate;
use App\Domains\Maintenance\Services\MaintenanceLifecycle;

/**
 * BR-82 — updates are `public` (client/owner readable) or `internal`
 * (staff only). Internal rows must NEVER appear in owner/client payloads,
 * and the request-level `is_owner_visible` / `is_client_visible` portal
 * flags give staff the per-request narrow matrix.
 */
beforeEach(function () {
    Notification::fake();
    $this->ctx = maintenanceContext();
    $this->lifecycle = app(MaintenanceLifecycle::class);

    $this->request = $this->lifecycle->submit(
        $this->ctx['property'],
        $this->ctx['client']->user,
        maintenanceRequestAttrs(),
    );
    $this->lifecycle->triage($this->request, $this->ctx['staff']);
    $this->lifecycle->assign($this->request, $this->ctx['staff'], $this->ctx['staff']);
    $this->lifecycle->progress($this->request, $this->ctx['staff'], 'Plumber scheduled for Thursday.', 'public');
    $this->lifecycle->progress($this->request, $this->ctx['staff'], 'Owner asked us to keep the cost quiet for now.', 'internal');
});

it('shows staff every update regardless of visibility (BR-82)', function () {
    $updates = $this->request->refresh()->updatesFor('staff');

    expect($updates)->toHaveCount(2)
        ->and($updates->map(fn ($u) => $u->visibility->value))->toContain('internal');
});

it('never exposes internal updates to the client (BR-82)', function () {
    $updates = $this->request->refresh()->updatesFor('client');

    expect($updates)->toHaveCount(1)
        ->and($updates->map(fn ($u) => $u->visibility->value)->unique()->all())->toBe(['public'])
        ->and($updates->pluck('body'))->each(fn ($body) => expect($body->value)->not->toContain('quiet'));
});

it('never exposes internal updates to the owner (BR-82)', function () {
    $updates = $this->request->refresh()->updatesFor('owner');

    expect($updates)->toHaveCount(1)
        ->and($updates->map(fn ($u) => $u->visibility->value)->unique()->all())->toBe(['public']);
});

it('hides the whole request from the owner when is_owner_visible is false', function () {
    $this->lifecycle->setPortalVisibility($this->request, $this->ctx['staff'], ownerVisible: false, clientVisible: true);

    expect($this->request->refresh()->is_owner_visible)->toBeFalse()
        // The owner-audience payload drops to nothing; the client payload
        // still flows.
        ->and($this->request->updatesFor('owner'))->toBeEmpty()
        ->and($this->request->updatesFor('client'))->not->toBeEmpty();
});

it('hides the whole request from the client when is_client_visible is false', function () {
    $this->lifecycle->setPortalVisibility($this->request, $this->ctx['staff'], ownerVisible: true, clientVisible: false);

    expect($this->request->refresh()->is_client_visible)->toBeFalse()
        ->and($this->request->updatesFor('client'))->toBeEmpty()
        ->and($this->request->updatesFor('owner'))->not->toBeEmpty();
});

it('hides the request from both audiences but never from staff', function () {
    $this->lifecycle->setPortalVisibility($this->request, $this->ctx['staff'], ownerVisible: false, clientVisible: false);

    expect($this->request->refresh()->updatesFor('owner'))->toBeEmpty()
        ->and($this->request->updatesFor('client'))->toBeEmpty()
        ->and($this->request->updatesFor('staff'))->toHaveCount(2);
});

it('lets only staff flip the portal visibility flags', function () {
    expect(fn () => $this->lifecycle->setPortalVisibility($this->request, $this->ctx['client']->user, ownerVisible: false, clientVisible: false))
        ->toThrow(MaintenanceNotReportable::class);
});

it('filters the audience at the query level so new internal rows can never leak', function () {
    // The DB-level scope: an owner-audience query never returns internal
    // rows even when composed ad hoc.
    $query = MaintenanceUpdate::query()
        ->where('maintenance_request_id', $this->request->id)
        ->visibleTo('owner');

    expect($query->count())->toBe(1)
        ->and($query->get()->map(fn ($u) => $u->visibility->value)->unique()->all())->toBe(['public']);
});
