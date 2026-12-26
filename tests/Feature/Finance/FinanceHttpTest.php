<?php

declare(strict_types=1);

use App\Domains\Branches\Models\Branch;
use App\Domains\Files\Models\FileItem;
use App\Domains\Finance\Enums\DepositTransactionType;
use App\Domains\Finance\Enums\PaymentMethod;
use App\Domains\Finance\Enums\PaymentType;
use App\Domains\Finance\Models\DepositTransaction;
use App\Domains\Finance\Models\ManagementFee;
use App\Domains\Finance\Models\OwnerPayout;
use App\Domains\Finance\Models\Payment;
use App\Domains\Finance\Models\PaymentAllocation;
use App\Domains\Finance\Services\AllocationService;
use App\Domains\Finance\Services\FeeCalculator;
use App\Domains\Finance\Services\PaymentRecorder;
use App\Domains\Finance\Services\PayoutCalculator;
use App\Domains\Property\Models\PropertyManagementAgreement;
use App\Domains\Users\Models\User;
use Spatie\Permission\PermissionRegistrar;

/**
 * W4 — the staff FINANCE HTTP surface (04-FINANCE-HTTP §G): branch-
 * scoped reads (UD-01 via BranchAccess), recording/allocating/reversing
 * over the append-only ledger via the ONLY writers (PaymentRecorder,
 * AllocationService, DepositService, FeeCalculator, PayoutCalculator),
 * the BR-76 403 for a wrong-branch recorder, the 404-pattern isolation
 * (foreign workspace AND foreign branch), and the four-eyes payout
 * gates. The payment-reversal ROUTE is intentionally absent (permission
 * decision OPEN) and is asserted absent.
 */
beforeEach(function () {
    $this->seed(RoleAndPermissionSeeder::class);
    $this->seed(ModuleSeeder::class);

    $this->bundle = financeActiveLease();
    $this->workspace = $this->bundle['workspace'];
    $this->branch = $this->bundle['branch'];
    $this->lease = $this->bundle['lease'];
    $this->staff = $this->bundle['staff'];
    $this->manager = $this->bundle['manager'];
    $this->schedules = $this->bundle['monthlySchedules'];
    $this->feePeriod = $this->schedules[0]->period_month->format('Y-m');

    $this->recorder = app(PaymentRecorder::class);

    // Workspace Admin role — unrestricted via BranchAccess, no branches.
    $this->admin = User::factory()->create();
    grantRoleOnWorkspace($this->admin, 'Admin', $this->workspace);

    // Staff of ANOTHER branch of the same workspace (restricted).
    $this->otherBranch = Branch::factory()->createOne(['workspace_id' => $this->workspace->id, 'slug' => 'hulhumale', 'name' => 'Hulhumalé']);
    $this->outsider = User::factory()->create();
    grantRoleOnWorkspace($this->outsider, 'Staff', $this->workspace);
    $this->otherBranch->users()->syncWithoutDetaching([$this->outsider->id]);

    // Receptionist — NO financial permission at all (BR-76).
    $this->receptionist = User::factory()->create();
    grantRoleOnWorkspace($this->receptionist, 'Receptionist', $this->workspace);
    $this->branch->users()->syncWithoutDetaching([$this->receptionist->id]);

    $this->ownerUser = $this->bundle['listing']->ownerProfile->user;
    $this->clientUser = $this->bundle['client']->user;

    // Portal users are workspace members (identity paths resolve inside
    // the /w/{workspace} mount).
    joinWorkspace($this->clientUser, $this->workspace, 'Client');
    joinWorkspace($this->ownerUser, $this->workspace, 'Owner');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->workspace->id);

    $this->url = fn (string $path = '') => workspaceUrl($this->workspace, $path);
});

/** A receipt recorded in the period (cash basis) and fully allocated. */
function h4PaidPeriod(): array
{
    $test = test();

    $payment = $test->recorder->record($test->lease, $test->staff, [
        'amount' => '15000.00',
        'method' => PaymentMethod::Cash,
        'paidAt' => $test->schedules[0]->due_date->toDateString(),
    ]);
    app(AllocationService::class)->allocate($payment, $test->staff, [$test->schedules[0]->id => '15000.00']);

    return [$payment, h4SeedAgreement()];
}

function h4SeedAgreement(): PropertyManagementAgreement
{
    $test = test();

    return PropertyManagementAgreement::factory()->active()->percentageFee(10)->createOne([
        'workspace_id' => $test->workspace->id,
        'property_id' => $test->bundle['property']->id,
        'owner_profile_id' => $test->bundle['listing']->owner_profile_id,
        'effective_from' => now()->subYear()->toDateString(),
    ]);
}

// ── Reads: schedules + payments ───────────────────────────────────────────

it('redirects a guest away from the finance surface', function () {
    $this->get(($this->url)('/finance/payments'))->assertRedirect();
});

it('refuses the payment index without any finance permission (BR-76)', function () {
    $this->actingAs($this->receptionist)->get(($this->url)('/finance/payments'))->assertForbidden();
});

it('refuses the schedule index without any finance permission', function () {
    $this->actingAs($this->receptionist)->get(($this->url)('/finance/rent-schedules'))->assertForbidden();
});

it('lists payments without any status field (the column does not exist)', function () {
    $this->recorder->record($this->lease, $this->staff, [
        'amount' => '100.00', 'method' => PaymentMethod::Cash, 'paidAt' => $this->schedules[0]->due_date->toDateString(),
    ]);

    $this->actingAs($this->staff)->get(($this->url)('/finance/payments'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Finance/Payments/Index', false)
            ->has('payments.data', 1)
            ->where('payments.data.0', fn ($row) => ! array_key_exists('status', (array) $row))
            ->where('payments.data.0.type', 'payment'));
});

it('scopes the payment index to the assigned branches and cannot leak via the branch filter', function () {
    $this->recorder->record($this->lease, $this->staff, [
        'amount' => '100.00', 'method' => PaymentMethod::Cash, 'paidAt' => $this->schedules[0]->due_date->toDateString(),
    ]);

    // Restricted staff of ANOTHER branch sees nothing.
    $this->actingAs($this->outsider)->get(($this->url)('/finance/payments'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('payments.data', []));

    // A foreign branch filter cannot widen the allow-list.
    $this->actingAs($this->staff)->get(($this->url)('/finance/payments?branch_id='.$this->otherBranch->id))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('payments.data', []));

    // The unrestricted Admin sees the row.
    $this->actingAs($this->admin)->get(($this->url)('/finance/payments'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('payments.data', 1));

    // Search rides the receipt reference.
    $receipt = Payment::query()->sole()->receipt_number;
    $this->actingAs($this->admin)->get(($this->url)('/finance/payments?q='.urlencode(substr($receipt, -5))))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('payments.data', 1));
});

it('404s a cross-branch payment for restricted staff but serves the unrestricted admin', function () {
    $payment = $this->recorder->record($this->lease, $this->staff, [
        'amount' => '100.00', 'method' => PaymentMethod::Cash, 'paidAt' => $this->schedules[0]->due_date->toDateString(),
    ]);

    $this->actingAs($this->outsider)->get(($this->url)('/finance/payments/'.$payment->id))->assertNotFound();

    $this->actingAs($this->admin)->get(($this->url)('/finance/payments/'.$payment->id))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('Finance/Payments/Show', false)
            ->where('payment.id', $payment->id)
            ->where('can_reverse', false));
});

it('404s a foreign-workspace payment on show', function () {
    $foreign = financeActiveLease();
    $foreignPayment = app(PaymentRecorder::class)->record($foreign['lease'], $foreign['staff'], [
        'amount' => '50.00', 'method' => PaymentMethod::Cash, 'paidAt' => $foreign['monthlySchedules'][0]->due_date->toDateString(),
    ]);

    $this->actingAs($this->staff)->get(($this->url)('/finance/payments/'.$foreignPayment->id))->assertNotFound();
});

it('scopes the schedule index to the assigned branches', function () {
    $this->actingAs($this->outsider)->get(($this->url)('/finance/rent-schedules'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('schedules.data', []));

    $this->actingAs($this->admin)->get(($this->url)('/finance/rent-schedules'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('Finance/RentSchedules/Index', false)->has('schedules.data', 13));
});

// ── Record payment ────────────────────────────────────────────────────────

it('records a payment on a lease over HTTP (receipt row + workspace sequence)', function () {
    $this->actingAs($this->staff)
        ->post(($this->url)("/leases/{$this->lease->id}/payments"), [
            'amount' => '15000.00',
            'method' => 'cash',
            'paid_at' => $this->schedules[0]->due_date->toDateString(),
            'external_reference' => 'FT260118-77',
            'notes' => 'January rent',
        ])
        ->assertRedirect();

    $payment = Payment::query()->sole();
    expect($payment->amount)->toBe('15000.00')
        ->and($payment->method->value)->toBe('cash')
        ->and($payment->type->value)->toBe('payment')
        ->and($payment->external_reference)->toBe('FT260118-77')
        ->and($payment->receipt_number)->toMatch('/^RCP-/')
        ->and($payment->recorded_by_user_id)->toBe($this->staff->id);
});

it('403s a wrong-branch recorder (BR-76) and 404s a caller without the permission', function () {
    // Branch-B staff holds `record payments` but sits on the wrong branch.
    $this->actingAs($this->outsider)
        ->post(($this->url)("/leases/{$this->lease->id}/payments"), [
            'amount' => '100.00', 'method' => 'cash', 'paid_at' => $this->schedules[0]->due_date->toDateString(),
        ])
        ->assertForbidden();

    expect(Payment::query()->count())->toBe(0);

    // Receptionist: no `record payments` at all → the row lane is 404.
    $this->actingAs($this->receptionist)
        ->post(($this->url)("/leases/{$this->lease->id}/payments"), [
            'amount' => '100.00', 'method' => 'cash', 'paid_at' => $this->schedules[0]->due_date->toDateString(),
        ])
        ->assertNotFound();
});

it('422s an invalid payment payload (shape gate)', function () {
    $this->actingAs($this->staff)->postJson(($this->url)("/leases/{$this->lease->id}/payments"), [
        'amount' => '0.00', 'method' => 'cash', 'paid_at' => $this->schedules[0]->due_date->toDateString(),
    ])->assertInvalid('amount');

    $this->actingAs($this->staff)->postJson(($this->url)("/leases/{$this->lease->id}/payments"), [
        'amount' => '10.00', 'method' => 'crypto', 'paid_at' => $this->schedules[0]->due_date->toDateString(),
    ])->assertInvalid('method');

    $this->actingAs($this->staff)->postJson(($this->url)("/leases/{$this->lease->id}/payments"), [
        'amount' => '10.00', 'method' => 'cash',
    ])->assertInvalid('paid_at');

    expect(Payment::query()->count())->toBe(0);
});

it('422s a duplicate external reference with the friendly field error', function () {
    $payload = [
        'amount' => '15000.00',
        'method' => 'bank_transfer',
        'paid_at' => $this->schedules[0]->due_date->toDateString(),
        'external_reference' => 'FT260118-77',
    ];

    $this->actingAs($this->staff)->post(($this->url)("/leases/{$this->lease->id}/payments"), $payload)->assertRedirect();

    $this->actingAs($this->staff)->postJson(($this->url)("/leases/{$this->lease->id}/payments"), $payload)
        ->assertInvalid('externalReference');
});

// ── Allocate / reverse allocation ─────────────────────────────────────────

it('auto-allocates oldest-due-first over HTTP and settles the schedule', function () {
    $payment = $this->recorder->record($this->lease, $this->staff, [
        'amount' => '15000.00', 'method' => PaymentMethod::Cash, 'paidAt' => $this->schedules[0]->due_date->toDateString(),
    ]);

    $this->actingAs($this->manager)->post(($this->url)("/finance/payments/{$payment->id}/allocate"))->assertRedirect();

    // Oldest-due-first: the advance charge falls due before month 1.
    expect($this->bundle['advanceSchedule']->refresh()->status->value)->toBe('settled')
        ->and(PaymentAllocation::query()->count())->toBe(1);
});

it('allocates an explicit partial plan and caps at the payment remainder (422)', function () {
    $payment = $this->recorder->record($this->lease, $this->staff, [
        'amount' => '5000.00', 'method' => PaymentMethod::Cash, 'paidAt' => $this->schedules[0]->due_date->toDateString(),
    ]);

    $this->actingAs($this->manager)->post(($this->url)("/finance/payments/{$payment->id}/allocate"), [
        'plan' => [['rent_schedule_id' => $this->schedules[0]->id, 'amount' => '3000.00']],
    ])->assertRedirect();

    expect($this->schedules[0]->refresh()->status->value)->toBe('partial')
        ->and((string) app(AllocationService::class)->availableAmount($payment))->toBe('2000.00');

    // The plan exceeds the unallocated remainder → 422, nothing partial persists.
    $this->actingAs($this->manager)->postJson(($this->url)("/finance/payments/{$payment->id}/allocate"), [
        'plan' => [['rent_schedule_id' => $this->schedules[1]->id, 'amount' => '2500.00']],
    ])->assertInvalid('amount');

    expect(PaymentAllocation::query()->count())->toBe(1)
        ->and((string) app(AllocationService::class)->availableAmount($payment))->toBe('2000.00');
});

it('422s a plan targeting a schedule of another lease', function () {
    $payment = $this->recorder->record($this->lease, $this->staff, [
        'amount' => '1000.00', 'method' => PaymentMethod::Cash, 'paidAt' => $this->schedules[0]->due_date->toDateString(),
    ]);

    $foreign = financeActiveLease();

    $this->actingAs($this->manager)->postJson(($this->url)("/finance/payments/{$payment->id}/allocate"), [
        'plan' => [['rent_schedule_id' => $foreign['monthlySchedules'][0]->id, 'amount' => '500.00']],
    ])->assertInvalid('plan.0.rent_schedule_id');
});

it('404s allocation for a caller without manage allocations', function () {
    $payment = $this->recorder->record($this->lease, $this->staff, [
        'amount' => '1000.00', 'method' => PaymentMethod::Cash, 'paidAt' => $this->schedules[0]->due_date->toDateString(),
    ]);

    $this->actingAs($this->receptionist)
        ->post(($this->url)("/finance/payments/{$payment->id}/allocate"))
        ->assertNotFound();
});

it('reverses an allocation once with a mandatory reason and restores the schedule', function () {
    [$payment] = h4PaidPeriod();

    $allocation = PaymentAllocation::query()->sole();

    // No reason → 422.
    $this->actingAs($this->manager)
        ->postJson(($this->url)("/finance/payment-allocations/{$allocation->id}/reverse"), [])
        ->assertInvalid('reason');

    $this->actingAs($this->manager)
        ->post(($this->url)("/finance/payment-allocations/{$allocation->id}/reverse"), ['reason' => 'Wrong schedule'])
        ->assertRedirect();

    expect($allocation->refresh()->status->value)->toBe('reversed')
        ->and($allocation->reversed_by_user_id)->toBe($this->manager->id)
        ->and($this->schedules[0]->refresh()->status->value)->toBe('pending');

    // Second reversal → 422 (the row stays as the audit trail).
    $this->actingAs($this->manager)
        ->postJson(($this->url)("/finance/payment-allocations/{$allocation->id}/reverse"), ['reason' => 'again'])
        ->assertInvalid('status');
});

// ── Deposits ──────────────────────────────────────────────────────────────

it('records deposit movements and keeps the cached totals equal to the ledger', function () {
    $deposit = $this->lease->securityDeposit()->sole();

    $this->actingAs($this->staff)
        ->post(($this->url)("/finance/security-deposits/{$deposit->id}/movements"), [
            'type' => 'deposit', 'amount' => '1000.00', 'reference' => 'DEP-1',
        ])
        ->assertRedirect();

    $this->actingAs($this->staff)
        ->post(($this->url)("/finance/security-deposits/{$deposit->id}/movements"), [
            'type' => 'deduction', 'amount' => '250.00', 'reason' => 'Broken window',
        ])
        ->assertRedirect();

    $deposit->refresh();
    expect($deposit->total_deposited)->toBe('1000.00')
        ->and($deposit->total_deducted)->toBe('250.00')
        ->and($deposit->balance)->toBe('750.00')
        ->and(DepositTransaction::query()->count())->toBe(2);
});

it('422s a deduction without a reason and a negative balance', function () {
    $deposit = $this->lease->securityDeposit()->sole();

    $this->actingAs($this->staff)->postJson(($this->url)("/finance/security-deposits/{$deposit->id}/movements"), [
        'type' => 'deduction', 'amount' => '100.00',
    ])->assertInvalid('reason');

    $this->actingAs($this->staff)
        ->post(($this->url)("/finance/security-deposits/{$deposit->id}/movements"), ['type' => 'deposit', 'amount' => '100.00'])
        ->assertRedirect();

    // The balance cannot go negative (service gate → 422).
    $this->actingAs($this->staff)->postJson(($this->url)("/finance/security-deposits/{$deposit->id}/movements"), [
        'type' => 'deduction', 'amount' => '500.00', 'reason' => 'Too much',
    ])->assertInvalid('amount');
});

it('denies the deposit refund to Staff (four-eyes) and caps the manager at what was received', function () {
    $deposit = $this->lease->securityDeposit()->sole();

    // Staff holds `manage deposits` but NOT `approve payouts` (BR-74).
    $this->actingAs($this->staff)->post(($this->url)("/finance/security-deposits/{$deposit->id}/refund"), [
        'amount' => '100.00', 'reason' => 'Move-out',
    ])->assertNotFound();

    // Nothing received yet — even the manager is capped at total_deposited.
    $this->actingAs($this->manager)->postJson(($this->url)("/finance/security-deposits/{$deposit->id}/refund"), [
        'amount' => '100.00', 'reason' => 'Move-out',
    ])->assertInvalid('amount');

    $this->actingAs($this->staff)
        ->post(($this->url)("/finance/security-deposits/{$deposit->id}/movements"), ['type' => 'deposit', 'amount' => '1000.00'])
        ->assertRedirect();

    $this->actingAs($this->manager)
        ->post(($this->url)("/finance/security-deposits/{$deposit->id}/refund"), ['amount' => '500.00', 'reason' => 'Move-out'])
        ->assertRedirect();

    $deposit->refresh();
    expect($deposit->total_refunded)->toBe('500.00')
        ->and($deposit->balance)->toBe('500.00')
        // BOTH ledgers moved atomically: the deposit movement + the cash-side refund receipt.
        ->and(DepositTransaction::query()->where('type', DepositTransactionType::Refund->value)->count())->toBe(1)
        ->and(Payment::query()->where('type', PaymentType::Refund->value)->count())->toBe(1);
});

it('shows clients only their own deposit on the portal path', function () {
    $deposit = $this->lease->securityDeposit()->sole();
    $clientUser = $this->bundle['client']->user;

    $this->actingAs($clientUser)->get(($this->url)('/my/finance/deposit'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('deposit.id', $deposit->id));
});

// ── Fees ──────────────────────────────────────────────────────────────────

it('calculates the management fee from the active agreement over HTTP', function () {
    h4SeedAgreement();

    // The percentage fee is based on the period's NET cash received.
    $this->recorder->record($this->lease, $this->staff, [
        'amount' => '15000.00', 'method' => PaymentMethod::Cash, 'paidAt' => $this->schedules[0]->due_date->toDateString(),
    ]);

    $this->actingAs($this->staff)
        ->post(($this->url)("/leases/{$this->lease->id}/fees"), ['period_month' => $this->feePeriod])
        ->assertRedirect();

    $fee = ManagementFee::query()->sole();
    expect($fee->computed_amount)->toBe('1500.00')
        ->and($fee->status->value)->toBe('active')
        ->and($fee->calculated_by_user_id)->toBe($this->staff->id);
});

it('422s the fee calculation without an agreement and voids only with a reason', function () {
    // No agreement exists (U5) → the service's 422, never a default rate.
    $this->actingAs($this->staff)->postJson(($this->url)("/leases/{$this->lease->id}/fees"), [
        'period_month' => $this->feePeriod,
    ])->assertInvalid('agreement');

    h4SeedAgreement();
    $this->actingAs($this->staff)
        ->post(($this->url)("/leases/{$this->lease->id}/fees"), ['period_month' => $this->feePeriod])
        ->assertRedirect();

    $fee = ManagementFee::query()->sole();

    $this->actingAs($this->staff)->postJson(($this->url)("/finance/management-fees/{$fee->id}/void"), [])
        ->assertInvalid('reason');

    $this->actingAs($this->staff)
        ->post(($this->url)("/finance/management-fees/{$fee->id}/void"), ['reason' => 'Agreement changed'])
        ->assertRedirect();

    expect($fee->refresh()->status->value)->toBe('void')
        ->and($fee->void_reason)->toBe('Agreement changed');

    // Receptionist has no finance read at all.
    $this->actingAs($this->receptionist)->get(($this->url)('/finance/management-fees'))->assertForbidden();
});

it('422s a duplicate active fee for the same period', function () {
    h4SeedAgreement();

    $this->actingAs($this->staff)
        ->post(($this->url)("/leases/{$this->lease->id}/fees"), ['period_month' => $this->feePeriod])
        ->assertRedirect();

    $this->actingAs($this->staff)->postJson(($this->url)("/leases/{$this->lease->id}/fees"), [
        'period_month' => $this->feePeriod,
    ])->assertInvalid('period_month');
});

// ── Payouts (four-eyes) ───────────────────────────────────────────────────

function h4SeedPayout(): OwnerPayout
{
    [$payment, $agreement] = h4PaidPeriod();

    // Payouts walk fee-first (BR-75): the fee row must exist.
    app(FeeCalculator::class)->calculate(test()->lease, test()->feePeriod, test()->staff);

    return app(PayoutCalculator::class)->calculate(
        test()->lease,
        test()->feePeriod,
        test()->staff,
    );
}

it('walks calculated → approved → paid over HTTP with the four-eyes gates', function () {
    $payout = h4SeedPayout();

    // Staff lacks `approve payouts` — the policy denies the row (404).
    $this->actingAs($this->staff)
        ->post(($this->url)("/finance/owner-payouts/{$payout->id}/approve"))
        ->assertNotFound();
    expect($payout->refresh()->status->value)->toBe('calculated');

    $this->actingAs($this->manager)
        ->post(($this->url)("/finance/owner-payouts/{$payout->id}/approve"))
        ->assertRedirect();
    expect($payout->refresh()->status->value)->toBe('approved');

    // Approving again is a 422 (only calculated → approved).
    $this->actingAs($this->manager)->postJson(($this->url)("/finance/owner-payouts/{$payout->id}/approve"))
        ->assertInvalid('status');

    $this->actingAs($this->manager)
        ->post(($this->url)("/finance/owner-payouts/{$payout->id}/mark-paid"), ['bank_reference' => 'TRF-99110'])
        ->assertRedirect();
    expect($payout->refresh()->status->value)->toBe('paid')
        ->and($payout->payout_reference)->toBe('TRF-99110');

    // A PAID payout is locked history — void is a 422.
    $this->actingAs($this->manager)->postJson(($this->url)("/finance/owner-payouts/{$payout->id}/void"), [
        'reason' => 'after the fact',
    ])->assertInvalid('status');
});

it('voids a calculated payout with a mandatory reason', function () {
    $payout = h4SeedPayout();

    $this->actingAs($this->manager)->postJson(($this->url)("/finance/owner-payouts/{$payout->id}/void"), [])
        ->assertInvalid('reason');

    $this->actingAs($this->manager)
        ->post(($this->url)("/finance/owner-payouts/{$payout->id}/void"), ['reason' => 'Duplicate period'])
        ->assertRedirect();

    expect($payout->refresh()->status->value)->toBe('void');
});

it('scopes the payout index to the assigned branches (reconciled BR-77 scope)', function () {
    $payout = h4SeedPayout();

    // The branch-B staff member sees nothing; the Admin sees the payout.
    $this->actingAs($this->outsider)->get(($this->url)('/finance/owner-payouts'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('payouts.data', []));

    $this->actingAs($this->admin)->get(($this->url)('/finance/owner-payouts'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('Finance/Payouts/Index', false)->has('payouts.data', 1));

    $this->actingAs($this->outsider)->get(($this->url)('/finance/owner-payouts/'.$payout->id))->assertNotFound();
});

// ── Statements ────────────────────────────────────────────────────────────

it('generates the statement file item over HTTP and 404s the download before it exists', function () {
    $payout = h4SeedPayout();

    // No statement file yet → nothing to serve.
    $this->actingAs($this->ownerUser)
        ->get(($this->url)("/owner/finance/payouts/{$payout->id}/statement"))
        ->assertNotFound();

    $this->actingAs($this->staff)
        ->post(($this->url)("/finance/owner-payouts/{$payout->id}/statement"))
        ->assertRedirect();

    expect($payout->refresh()->statement_file_item_id)->not->toBeNull()
        ->and(FileItem::query()->where('owner_type', 'owner_payout')->count())->toBe(1);

    // The OWNER downloads it through the existing file authorization.
    $this->actingAs($this->ownerUser)
        ->get(($this->url)("/owner/finance/payouts/{$payout->id}/statement"))
        ->assertOk();
});

// ── The blocked route ─────────────────────────────────────────────────────

it('has NO payment-reversal route (the permission decision is OPEN)', function () {
    $payment = $this->recorder->record($this->lease, $this->staff, [
        'amount' => '100.00', 'method' => PaymentMethod::Cash, 'paidAt' => $this->schedules[0]->due_date->toDateString(),
    ]);

    // POSTing to the absent route can never reach the ledger: Laravel
    // answers 405 (no POST route at that path) or 404 (the fallback) —
    // never a reversal row.
    $response = $this->actingAs($this->admin)
        ->post(($this->url)("/finance/payments/{$payment->id}/reverse"), ['reason' => 'x']);

    expect(in_array($response->getStatusCode(), [404, 405], true))->toBeTrue()
        ->and(Payment::query()->where('type', PaymentType::Reversal->value)->count())->toBe(0);
});
