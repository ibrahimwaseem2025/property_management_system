<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Branches\Services\BranchAccess;
use App\Domains\Finance\Enums\PaymentMethod;
use App\Domains\Finance\Models\OwnerPayout;
use App\Domains\Finance\Models\Payment;
use App\Domains\Finance\Services\AllocationService;
use App\Domains\Finance\Services\FeeCalculator;
use App\Domains\Finance\Services\PaymentRecorder;
use App\Domains\Finance\Services\PayoutCalculator;
use App\Domains\Property\Models\PropertyManagementAgreement;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Support\WorkspaceContext;
use Spatie\Permission\PermissionRegistrar;

/**
 * W4 prerequisite (00 §3 / C12) — the BR-77 LEDGER SCOPES reconciled with
 * BranchAccess::branchIdsFor semantics:
 *
 *  - a platform SUPER ADMIN with no branch_user rows sees the workspace's
 *    ledger rows (unrestricted — no branch clause);
 *  - a workspace `Admin` ROLE holder (no branch rows) sees them too
 *    (BranchAccess exempts the Admin role; the old `1 = 0` arm did not);
 *  - restricted staff see ONLY their assigned branches (deny-by-default);
 *  - a branch-less staff member sees NOTHING (empty allow-list).
 *
 * The ledger WRITE logic is untouched — only the scoping semantics moved
 * onto BranchAccess.
 */
beforeEach(function () {
    $this->seed(RoleAndPermissionSeeder::class);

    $this->bundle = financeActiveLease();
    $this->workspace = $this->bundle['workspace'];
    $this->branch = $this->bundle['branch'];
    $this->lease = $this->bundle['lease'];
    $this->staff = $this->bundle['staff'];
    $this->manager = $this->bundle['manager'];

    $this->recorder = app(PaymentRecorder::class);

    $this->payment = $this->recorder->record($this->lease, $this->staff, [
        'amount' => '15000.00',
        'method' => PaymentMethod::Cash,
        'paidAt' => $this->bundle['monthlySchedules'][0]->due_date->toDateString(),
    ]);

    // Workspace admin role, NO branch assignments.
    $this->admin = User::factory()->create();
    grantRoleOnWorkspace($this->admin, 'Admin', $this->workspace);

    // Restricted staff with NO branch assignments (deny-by-default).
    $this->branchless = User::factory()->create();
    grantRoleOnWorkspace($this->branchless, 'Staff', $this->workspace);

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->workspace->id);
});

function payoutForLedgerScopeTest(): OwnerPayout
{
    $test = test();

    $feePeriod = $test->bundle['monthlySchedules'][0]->period_month->format('Y-m');
    $payment = $test->recorder->record($test->lease, $test->staff, [
        'amount' => '5000.00',
        'method' => PaymentMethod::Cash,
        'paidAt' => $test->bundle['monthlySchedules'][0]->due_date->toDateString(),
    ]);
    app(AllocationService::class)->allocate(
        $payment,
        $test->staff,
        [$test->bundle['monthlySchedules'][0]->id => '5000.00'],
    );
    PropertyManagementAgreement::factory()->active()->percentageFee(10)->createOne([
        'workspace_id' => $test->workspace->id,
        'property_id' => $test->bundle['property']->id,
        'owner_profile_id' => $test->bundle['listing']->owner_profile_id,
        'effective_from' => now()->subYear()->toDateString(),
    ]);
    app(FeeCalculator::class)->calculate($test->lease, $feePeriod, $test->staff);

    return app(PayoutCalculator::class)->calculate($test->lease, $feePeriod, $test->staff);
}

it('lets a super admin with no branch rows see the ledger (unrestricted)', function () {
    $super = User::factory()->create();
    makeSuperAdmin($super);

    app(WorkspaceContext::class)->set($this->workspace);
    try {
        expect(Payment::query()->visibleTo($super)->count())->toBe(1)
            ->and(Payment::query()->visibleTo($super)->whereKey($this->payment->id)->exists())->toBeTrue();
    } finally {
        app(WorkspaceContext::class)->set(null);
    }
});

it('lets a workspace Admin role holder with no branch rows see the ledger', function () {
    app(WorkspaceContext::class)->set($this->workspace);
    try {
        expect(app(BranchAccess::class)->isUnrestricted($this->admin, $this->workspace->id))->toBeTrue()
            ->and(Payment::query()->visibleTo($this->admin)->count())->toBe(1)
            ->and(Payment::query()->visibleTo($this->admin)->whereKey($this->payment->id)->exists())->toBeTrue();
    } finally {
        app(WorkspaceContext::class)->set(null);
    }
});

it('scopes restricted staff to their assigned branches only', function () {
    app(WorkspaceContext::class)->set($this->workspace);
    try {
        expect(Payment::query()->visibleTo($this->staff)->count())->toBe(1)
            ->and(Payment::query()->visibleTo($this->staff)->sole()->branch_id)->toBe($this->branch->id);
    } finally {
        app(WorkspaceContext::class)->set(null);
    }

    // Staff of ANOTHER branch of the same workspace sees none of it.
    $otherBranch = Branch::factory()->createOne(['workspace_id' => $this->workspace->id, 'slug' => 'hulhumale', 'name' => 'Hulhumalé']);
    $outsider = User::factory()->create();
    grantRoleOnWorkspace($outsider, 'Staff', $this->workspace);
    $otherBranch->users()->syncWithoutDetaching([$outsider->id]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->workspace->id);

    app(WorkspaceContext::class)->set($this->workspace);
    try {
        expect(Payment::query()->visibleTo($outsider)->count())->toBe(0);
    } finally {
        app(WorkspaceContext::class)->set(null);
    }
});

it('shows a branchless staff member nothing (deny-by-default)', function () {
    app(WorkspaceContext::class)->set($this->workspace);
    try {
        expect(Payment::query()->visibleTo($this->branchless)->count())->toBe(0);
    } finally {
        app(WorkspaceContext::class)->set(null);
    }
});

it('reconciles the payout ledger scope the same way (super admin / Admin role / restricted / branchless)', function () {
    $payout = payoutForLedgerScopeTest();

    $super = User::factory()->create();
    makeSuperAdmin($super);

    app(WorkspaceContext::class)->set($this->workspace);
    try {
        expect(OwnerPayout::query()->visibleTo($super)->whereKey($payout->id)->exists())->toBeTrue()
            ->and(OwnerPayout::query()->visibleTo($this->admin)->whereKey($payout->id)->exists())->toBeTrue()
            ->and(OwnerPayout::query()->visibleTo($this->staff)->whereKey($payout->id)->exists())->toBeTrue()
            ->and(OwnerPayout::query()->visibleTo($this->branchless)->count())->toBe(0);
    } finally {
        app(WorkspaceContext::class)->set(null);
    }
});
