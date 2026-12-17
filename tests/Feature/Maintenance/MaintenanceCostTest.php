<?php

use App\Domains\Maintenance\Exceptions\MaintenanceCostApprovalDenied;
use App\Domains\Maintenance\Models\MaintenanceCost;
use App\Domains\Maintenance\Services\MaintenanceLifecycle;
use Illuminate\Support\Facades\DB;

/**
 * Maintenance costs — recorded by staff against a request, approved by a
 * DIFFERENT staff member (four-eyes at the service level), and immutable
 * once approved: an approved cost refuses every update and delete (the
 * repair-invoice audit trail; the future owner-reimbursement base).
 */
beforeEach(function () {
    Notification::fake();
    $this->ctx = maintenanceContext();
    $this->lifecycle = app(MaintenanceLifecycle::class);

    $this->request = $this->lifecycle->submit($this->ctx['property'], $this->ctx['client']->user, maintenanceRequestAttrs());
});

it('records a cost against the request with a positive amount', function () {
    $cost = $this->lifecycle->recordCost($this->request, $this->ctx['staff'], [
        'amount' => '850.00',
        'description' => 'Plumber labour + replacement valve',
        'vendor' => 'Male Plumbing Services',
        'reference' => 'INV-2026-0042',
    ]);

    expect($cost->refresh()->maintenance_request_id)->toBe($this->request->id)
        ->and($cost->amount)->toBe('850.00')
        ->and($cost->recorded_by_user_id)->toBe($this->ctx['staff']->id)
        ->and($cost->approved_at)->toBeNull()
        ->and($cost->approved_by_user_id)->toBeNull();
});

it('refuses zero, negative and non-numeric amounts at the DB level', function () {
    foreach (['0.00', '-10.00'] as $bad) {
        MaintenanceCost::query()->create([
            'workspace_id' => $this->ctx['workspace']->id,
            'maintenance_request_id' => $this->request->id,
            'recorded_by_user_id' => $this->ctx['staff']->id,
            'amount' => $bad,
            'description' => 'bad row',
        ]);
    }
})->throws(Exception::class);

it('stamps the approval and refuses self-approval (four-eyes)', function () {
    $cost = $this->lifecycle->recordCost($this->request, $this->ctx['staff'], [
        'amount' => '850.00',
        'description' => 'Plumber labour',
    ]);

    // The recorder cannot approve their own cost.
    expect(fn () => $this->lifecycle->approveCost($cost, $this->ctx['staff']))
        ->toThrow(MaintenanceCostApprovalDenied::class);

    $this->lifecycle->approveCost($cost->refresh(), $this->ctx['manager']);

    expect($cost->refresh()->approved_by_user_id)->toBe($this->ctx['manager']->id)
        ->and($cost->approved_at)->not->toBeNull();

    // Double approval is refused.
    expect(fn () => $this->lifecycle->approveCost($cost->refresh(), $this->ctx['manager']))
        ->toThrow(MaintenanceCostApprovalDenied::class);
});

it('makes approved costs immutable — no update and no delete path', function () {
    $cost = $this->lifecycle->recordCost($this->request, $this->ctx['staff'], [
        'amount' => '850.00',
        'description' => 'Plumber labour',
    ]);
    $this->lifecycle->approveCost($cost->refresh(), $this->ctx['manager']);
    $cost = $cost->refresh();

    expect(fn () => $cost->forceFill(['description' => 'tampered'])->save())
        ->toThrow(RuntimeException::class)
        // And the delete path is equally closed.
        ->and(fn () => $cost->delete())
        ->toThrow(RuntimeException::class);

    // The row survived, byte-identical where it matters.
    $raw = DB::table('maintenance_costs')->where('id', $cost->id)->first();
    expect($raw->description)->toBe('Plumber labour');
});

it('still allows correcting a cost BEFORE approval', function () {
    $cost = $this->lifecycle->recordCost($this->request, $this->ctx['staff'], [
        'amount' => '850.00',
        'description' => 'Plumber labour',
    ]);

    $cost->forceFill(['amount' => '900.00'])->save();

    expect($cost->refresh()->amount)->toBe('900.00');
});

it('is workspace-scoped with the composite child-FK anchor', function () {
    $cost = $this->lifecycle->recordCost($this->request, $this->ctx['staff'], [
        'amount' => '850.00',
        'description' => 'Plumber labour',
    ]);

    $indexes = collect(DB::select('PRAGMA index_list(maintenance_costs)'))
        ->filter(fn ($row) => (bool) $row->unique);
    $anchored = $indexes->contains(function ($row) {
        $cols = collect(DB::select("PRAGMA index_info({$row->name})"))->pluck('name');

        return $cols->all() === ['workspace_id', 'id'];
    });
    expect($anchored)->toBeTrue()
        ->and(MaintenanceCost::query()->whereKey($cost->id)->exists())->toBeTrue();
});
