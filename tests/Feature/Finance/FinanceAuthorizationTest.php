<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Finance\Enums\PaymentMethod;
use App\Domains\Finance\Models\Payment;
use App\Domains\Finance\Models\RentSchedule;
use App\Domains\Finance\Services\AllocationService;
use App\Domains\Finance\Services\DepositService;
use App\Domains\Finance\Services\FeeCalculator;
use App\Domains\Finance\Services\PaymentRecorder;
use App\Domains\Finance\Services\PayoutCalculator;
use App\Domains\Property\Models\PropertyManagementAgreement;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Support\WorkspaceContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\PermissionRegistrar;

/**
 * Phase R7 — finance authorization and isolation (BR-76: payments are
 * recorded by Specialist or Branch Manager — Receptionist has NO financial
 * access; BR-77: owners see only their own earnings, clients only their
 * own charges/payments, staff only their branches' money).
 *
 * Staff permissions are workspace-scoped (Spatie teams). Branch isolation
 * rides the lease: every finance row carries the lease's branch, and the
 * policies deny rows outside the actor's branch assignment until UD-01
 * widens the gate.
 */
beforeEach(function () {
    $this->seed(RoleAndPermissionSeeder::class);

    $this->bundle = financeActiveLease();
    $this->workspace = $this->bundle['workspace'];
    $this->branch = $this->bundle['branch'];
    $this->lease = $this->bundle['lease'];
    $this->client = $this->bundle['client'];
    $this->ownerUser = $this->bundle['listing']->ownerProfile->user;

    $this->manager = User::factory()->create();
    $this->specialist = User::factory()->create();
    $this->receptionist = User::factory()->create();

    grantRoleOnWorkspace($this->manager, 'Branch Manager', $this->workspace);
    grantRoleOnWorkspace($this->specialist, 'Staff', $this->workspace);
    grantRoleOnWorkspace($this->receptionist, 'Receptionist', $this->workspace);

    // The specialist/manager/receptionist sit on the lease's branch; the
    // "other branch" staff member below does not.
    $this->lease->branch->users()->syncWithoutDetaching([$this->manager->id, $this->specialist->id, $this->receptionist->id]);

    $this->recorder = app(PaymentRecorder::class);
    $this->deposits = app(DepositService::class);

    // Branch 2 of the same workspace, with its own staff member.
    $this->otherBranch = Branch::factory()->createOne(['workspace_id' => $this->workspace->id, 'slug' => 'hulhumale', 'name' => 'Hulhumalé']);
    $this->outsider = User::factory()->create();
    grantRoleOnWorkspace($this->outsider, 'Staff', $this->workspace);
    $this->otherBranch->users()->syncWithoutDetaching([$this->outsider->id]);

    // Permission checks resolve against the workspace team from here on
    // (the R6 authorization-suite pattern).
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->workspace->id);
});

it('gates the finance permission vocabulary to the right roles (BR-76)', function () {
    expect($this->specialist->can('record payments'))->toBeTrue()
        ->and($this->specialist->can('manage allocations'))->toBeTrue()
        ->and($this->specialist->can('manage deposits'))->toBeTrue()
        ->and($this->specialist->can('manage fees'))->toBeTrue()
        // The specialist NEVER approves payouts (manager-level, BR-74/75).
        ->and($this->specialist->can('approve payouts'))->toBeFalse();

    expect($this->manager->can('approve payouts'))->toBeTrue()
        ->and($this->manager->can('record payments'))->toBeTrue();

    // Receptionist: no financial access at all (BR-76).
    expect($this->receptionist->can('view finance'))->toBeFalse()
        ->and($this->receptionist->can('record payments'))->toBeFalse();
});

it('lets the specialist record payments on their branch and refuses the outsider branch', function () {
    $payment = $this->recorder->record($this->lease, $this->specialist, [
        'amount' => '15000.00', 'method' => PaymentMethod::Cash, 'paidAt' => '2026-01-18',
    ]);
    expect($payment->exists)->toBeTrue()
        ->and($payment->branch_id)->toBe($this->lease->branch_id);

    // A specialist of ANOTHER branch cannot record against this lease.
    expect(fn () => $this->recorder->record($this->lease, $this->outsider, [
        'amount' => '100.00', 'method' => PaymentMethod::Cash, 'paidAt' => '2026-01-19',
    ]))->toThrow(AuthorizationException::class);
});

it('scopes the specialist ledger view to their branch', function () {
    $this->recorder->record($this->lease, $this->specialist, [
        'amount' => '15000.00', 'method' => PaymentMethod::Cash, 'paidAt' => '2026-01-18',
    ]);

    $visible = Payment::query()
        ->visibleTo($this->specialist)
        ->get();

    expect($visible)->toHaveCount(1)
        ->and($visible->sole()->branch_id)->toBe($this->branch->id);

    // The outsider's branch view sees none of it.
    expect(Payment::query()->visibleTo($this->outsider)->count())->toBe(0);
});

it('isolates workspaces: staff of another workspace sees nothing', function () {
    $this->recorder->record($this->lease, $this->specialist, [
        'amount' => '15000.00', 'method' => PaymentMethod::Cash, 'paidAt' => '2026-01-18',
    ]);

    $otherBundle = financeActiveLease();

    $foreignStaff = User::factory()->create();
    grantRoleOnWorkspace($foreignStaff, 'Staff', $otherBundle['workspace']);
    $otherBundle['branch']->users()->syncWithoutDetaching([$foreignStaff->id]);

    expect(Payment::query()->withoutGlobalScope('workspace')->where('lease_id', $this->lease->id)->count())->toBe(1)
        ->and(Payment::query()->visibleTo($foreignStaff)->count())->toBe(0);
});

it('denies deposit refunds to staff without approve-payouts (BR-74 gate at the policy layer too)', function () {
    app(WorkspaceContext::class)->set($this->workspace);
    try {
        expect($this->specialist->can('approvePayout', $this->lease->securityDeposit()->sole()))->toBeFalse()
            ->and($this->manager->can('approvePayout', $this->lease->securityDeposit()->sole()))->toBeTrue();
    } finally {
        app(WorkspaceContext::class)->set(null);
    }
});

it('shows clients only their own schedules and payments (self-service, derived balances)', function () {
    $this->recorder->record($this->lease, $this->specialist, [
        'amount' => '15000.00', 'method' => PaymentMethod::Cash, 'paidAt' => $this->bundle['monthlySchedules'][0]->due_date->toDateString(),
    ]);

    // Another lease for a different client (its own workspace stack,
    // built before the context is scoped to the first workspace). The
    // receipt rides THAT lease's branch staff (BR-76).
    $other = financeActiveLease();
    $this->recorder->record($other['lease'], $other['staff'], [
        'amount' => '500.00', 'method' => PaymentMethod::Cash, 'paidAt' => '2026-01-19',
    ]);

    // The policy read: the client resolves rows THROUGH their lease only.
    $mine = RentSchedule::query()
        ->where('lease_id', $this->lease->id)
        ->get();
    expect($mine)->toHaveCount(13);

    // Cross-tenant access is refused at the policy; own rows read fine.
    // Resolve the probes BEFORE the context narrows the global scope.
    $otherSchedule = $other['lease']->schedules()->first();
    $ownSchedule = $this->lease->schedules()->first();

    app(WorkspaceContext::class)->set($this->workspace);
    try {
        expect($this->client->user->can('viewOwn', $otherSchedule))->toBeFalse()
            ->and($this->client->user->can('viewOwn', $ownSchedule))->toBeTrue();
    } finally {
        app(WorkspaceContext::class)->set(null);
    }
});

it('shows owners only their own payouts', function () {
    $feePeriod = $this->bundle['monthlySchedules'][0]->period_month->format('Y-m');
    // Month-1 rent received in the period (cash basis) and allocated.
    $receipt = $this->recorder->record($this->lease, $this->specialist, [
        'amount' => '15000.00', 'method' => PaymentMethod::Cash, 'paidAt' => $this->bundle['monthlySchedules'][0]->due_date->toDateString(),
    ]);
    app(AllocationService::class)->allocate(
        $receipt, $this->specialist,
        [$this->bundle['monthlySchedules'][0]->id => '15000.00'],
    );
    PropertyManagementAgreement::factory()->active()->percentageFee(10)->createOne([
        'workspace_id' => $this->workspace->id,
        'property_id' => $this->bundle['property']->id,
        'owner_profile_id' => $this->bundle['listing']->owner_profile_id,
        'effective_from' => now()->subYear()->toDateString(),
    ]);
    // Payouts walk fee-first (BR-75): the fee row exists before the payout.
    app(FeeCalculator::class)->calculate($this->lease, $feePeriod, $this->specialist);
    $payout = app(PayoutCalculator::class)->calculate($this->lease, $feePeriod, $this->specialist);

    // Another OWNER (its own workspace stack) must not read it — build
    // that stack and resolve the probe BEFORE scoping the context to the
    // first workspace (the global scope would hide the other rows).
    $other = financeActiveLease();
    $otherOwnerUser = $other['listing']->ownerProfile->user;

    app(WorkspaceContext::class)->set($this->workspace);
    try {
        expect($this->ownerUser->can('viewOwn', $payout))->toBeTrue()
            ->and($otherOwnerUser->can('viewOwn', $payout->refresh()))->toBeFalse();
    } finally {
        app(WorkspaceContext::class)->set(null);
    }
});
