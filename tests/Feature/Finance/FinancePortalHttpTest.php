<?php

declare(strict_types=1);

use App\Domains\Finance\Enums\PaymentMethod;
use App\Domains\Finance\Models\OwnerPayout;
use App\Domains\Finance\Models\Payment;
use App\Domains\Finance\Services\AllocationService;
use App\Domains\Finance\Services\FeeCalculator;
use App\Domains\Finance\Services\PaymentRecorder;
use App\Domains\Finance\Services\PayoutCalculator;
use App\Domains\Property\Models\PropertyManagementAgreement;
use App\Domains\Users\Models\User;
use Spatie\Permission\PermissionRegistrar;

/**
 * W4 — the CLIENT and OWNER portal finance surfaces: identity-based
 * `viewOwn` reads ONLY (BR-77). Rows resolve through the actor's
 * workspace-scoped client/owner profile — never BranchAccess, never a
 * finance permission. Another party's row is a 404, and the owner
 * payload is the anonymised OwnerStatementPayload shape (ADR-011):
 * `tenant.label = 'Tenant (anonymised)'`, no tenant names, no client
 * profile ids, no raw payout items.
 */
beforeEach(function () {
    $this->seed(RoleAndPermissionSeeder::class);
    $this->seed(ModuleSeeder::class);

    $this->bundle = financeActiveLease();
    $this->workspace = $this->bundle['workspace'];
    $this->lease = $this->bundle['lease'];
    $this->staff = $this->bundle['staff'];
    $this->manager = $this->bundle['manager'];
    $this->schedules = $this->bundle['monthlySchedules'];
    $this->feePeriod = $this->schedules[0]->period_month->format('Y-m');
    $this->recorder = app(PaymentRecorder::class);

    $this->clientUser = $this->bundle['client']->user;
    $this->ownerUser = $this->bundle['listing']->ownerProfile->user;

    // Portal users are workspace members (identity paths resolve inside
    // the /w/{workspace} mount).
    joinWorkspace($this->clientUser, $this->workspace, 'Client');
    joinWorkspace($this->ownerUser, $this->workspace, 'Owner');

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->workspace->id);

    $this->url = fn (string $path = '') => workspaceUrl($this->workspace, $path);
});

function h4PortalPayout(): OwnerPayout
{
    $test = test();

    $payment = $test->recorder->record($test->lease, $test->staff, [
        'amount' => '15000.00',
        'method' => PaymentMethod::Cash,
        'paidAt' => $test->schedules[0]->due_date->toDateString(),
    ]);
    app(AllocationService::class)->allocate($payment, $test->staff, [$test->schedules[0]->id => '15000.00']);

    PropertyManagementAgreement::factory()->active()->percentageFee(10)->createOne([
        'workspace_id' => $test->workspace->id,
        'property_id' => $test->bundle['property']->id,
        'owner_profile_id' => $test->bundle['listing']->owner_profile_id,
        'effective_from' => now()->subYear()->toDateString(),
    ]);
    app(FeeCalculator::class)->calculate($test->lease, $test->feePeriod, $test->staff);

    return app(PayoutCalculator::class)->calculate($test->lease, $test->feePeriod, $test->staff);
}

// ── Client portal ─────────────────────────────────────────────────────────

it('lets the client see ONLY their own schedules and payments', function () {
    $this->recorder->record($this->lease, $this->staff, [
        'amount' => '5000.00', 'method' => PaymentMethod::Cash, 'paidAt' => $this->schedules[0]->due_date->toDateString(),
    ]);

    // Another client's lease (own workspace stack, resolved before the
    // context narrows).
    $other = financeActiveLease();
    joinWorkspace($other['client']->user, $other['workspace'], 'Client');
    $otherPayment = $this->recorder->record($other['lease'], $other['staff'], [
        'amount' => '100.00', 'method' => PaymentMethod::Cash, 'paidAt' => $other['monthlySchedules'][0]->due_date->toDateString(),
    ]);

    $this->actingAs($this->clientUser)->get(($this->url)('/my/finance/schedules'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('schedules.data', 13)
            ->where('schedules.data.0.lease.lease_reference', $this->lease->lease_reference));

    $this->actingAs($this->clientUser)->get(($this->url)('/my/finance/payments'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('payments.data', 1)
            // The client sees receipt fields only — no staff identity.
            ->where('payments.data.0', fn ($row) => ! array_key_exists('recorded_by', (array) $row) && ! array_key_exists('status', (array) $row)));

    // Another client's receipt is a 404 on the detail path.
    $this->actingAs($this->clientUser)
        ->get(($this->url)('/my/finance/payments/'.$otherPayment->id))
        ->assertNotFound();

    $ownPayment = Payment::query()->where('client_profile_id', $this->bundle['client']->id)->sole();
    $this->actingAs($this->clientUser)
        ->get(($this->url)('/my/finance/payments/'.$ownPayment->id))
        ->assertOk();
});

// ── Owner portal ──────────────────────────────────────────────────────────

it('shows the owner ONLY their own payouts and never another owner\'s', function () {
    $payout = h4PortalPayout();

    $this->actingAs($this->ownerUser)->get(($this->url)('/owner/finance/payouts'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('payouts.data', 1)
            ->where('payouts.data.0.payout_reference', $payout->payout_reference));

    // A payout of ANOTHER owner in this workspace is a 404.
    $other = financeActiveLease();
    $otherPayout = (function () use ($other): OwnerPayout {
        $payment = app(PaymentRecorder::class)->record($other['lease'], $other['staff'], [
            'amount' => '15000.00', 'method' => PaymentMethod::Cash, 'paidAt' => $other['monthlySchedules'][0]->due_date->toDateString(),
        ]);
        app(AllocationService::class)->allocate($payment, $other['staff'], [$other['monthlySchedules'][0]->id => '15000.00']);
        PropertyManagementAgreement::factory()->active()->percentageFee(10)->createOne([
            'workspace_id' => $other['workspace']->id,
            'property_id' => $other['property']->id,
            'owner_profile_id' => $other['listing']->owner_profile_id,
            'effective_from' => now()->subYear()->toDateString(),
        ]);
        app(FeeCalculator::class)->calculate($other['lease'], $other['monthlySchedules'][0]->period_month->format('Y-m'), $other['staff']);

        return app(PayoutCalculator::class)->calculate(
            $other['lease'],
            $other['monthlySchedules'][0]->period_month->format('Y-m'),
            $other['staff'],
        );
    })();

    $this->actingAs($this->ownerUser)
        ->get(($this->url)('/owner/finance/payouts/'.$otherPayout->id))
        ->assertNotFound();

    expect(OwnerPayout::query()->count())->toBeGreaterThanOrEqual(2);
});

it('serves the owner the anonymised statement payload (no tenant names, no client ids)', function () {
    $payout = h4PortalPayout();

    $tenantName = $this->bundle['client']->user->fullName();
    expect($tenantName)->not->toBe('');

    $this->actingAs($this->ownerUser)
        ->get(($this->url)('/owner/finance/payouts/'.$payout->id))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('statement.payout')
            ->has('statement.property')
            ->has('statement.statement.lines')
            ->where('statement.tenant.label', 'Tenant (anonymised)')
            ->where('statement.statement.generated_for', 'owner')
            ->where('statement', fn ($payload) => ! str_contains(json_encode($payload), $tenantName)
                && ! array_key_exists('owner_profile_id', (array) $payload['payout'])
                && ! array_key_exists('lease_id', (array) $payload['payout'])));
});

it('downloads the owner statement through the payout file and 404s without one', function () {
    $payout = h4PortalPayout();

    // No statement file yet → 404.
    $this->actingAs($this->ownerUser)
        ->get(($this->url)('/owner/finance/payouts/'.$payout->id.'/statement'))
        ->assertNotFound();

    app(PayoutCalculator::class)->generateStatement($payout->refresh(), $this->staff);

    $this->actingAs($this->ownerUser)
        ->get(($this->url)('/owner/finance/payouts/'.$payout->id.'/statement'))
        ->assertOk();

    // The statement file item is owned by the payout and anonymised.
    $file = $payout->refresh()->statementFileItem;
    expect($file)->not->toBeNull()
        ->and($file->owner_type)->toBe('owner_payout')
        ->and($file->metadata['anonymised'] ?? false)->toBeTrue();
});

it('keeps the guest and foreign-member boundaries on the portal surfaces', function () {
    $payout = h4PortalPayout();

    $this->get(($this->url)('/my/finance/payments'))->assertRedirect();
    $this->get(($this->url)('/owner/finance/payouts'))->assertRedirect();

    // A staff member of the workspace CAN hold finance permissions, but a
    // non-member cannot even enter the workspace mount (403).
    $nonMember = User::factory()->create();
    $this->actingAs($nonMember)->get(($this->url)('/my/finance/payments'))->assertForbidden();
});
