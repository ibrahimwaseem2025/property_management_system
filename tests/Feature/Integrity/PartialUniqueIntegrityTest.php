<?php

declare(strict_types=1);

use App\Domains\Finance\Models\Payment;
use App\Domains\Leases\Models\Lease;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Integrity\CatalogInspection;

/**
 * Phase R9 — the PARTIAL-UNIQUE sweep, re-run over the LIVE schema on both
 * engines (the dual-engine pattern: every partial unique is written with
 * IDENTICAL statement text on SQLite and PostgreSQL — the R6 BR-54
 * doctrine). H1.2: the WHERE-clause presence check reads
 * `sqlite_master`/`pg_indexes` via `CatalogInspection`, and the engine-level
 * duplicate rejections below run unchanged on each engine (H1.5).
 */
beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    $this->workspace = Workspace::query()->firstOrFail();
    $this->lease = Lease::query()->firstOrFail();
});

/**
 * [index name, table] pairs — every partial unique the schema ships.
 * The WHERE-clause presence in the live definition proves the index is
 * PARTIAL (a plain unique would collide with the void/recreate walks).
 */
function partialUniques(): array
{
    return [
        ['leases_one_live_per_unit', 'leases'],
        ['rent_schedules_one_live_per_period', 'rent_schedules'],
        ['rental_applications_one_open_per_client_unit', 'rental_applications'],
        ['client_preferences_one_default_per_client', 'client_preferences'],
        ['owner_payouts_one_live_per_period', 'owner_payouts'],
        ['management_fees_one_active_per_period', 'management_fees'],
        ['payments_external_reference_dedup', 'payments'],
        ['property_media_one_primary_per_property', 'property_media'],
    ];
}

it('has every partial unique present WITH its WHERE clause in the live schema', function () {
    $missing = [];

    foreach (partialUniques() as [$name, $table]) {
        $sql = CatalogInspection::indexDefinitions($table)->get($name);

        if ($sql === null) {
            $missing[] = $name.' (missing)';

            continue;
        }

        if (! str_contains(strtolower($sql), 'where')) {
            $missing[] = $name.' (not partial — no WHERE clause)';
        }
    }

    expect($missing)->toBeEmpty();
});

it('refuses a duplicate live lease per unit at the engine level (BR-54)', function () {
    $lease = Lease::factory()->createOne([
        'workspace_id' => $this->workspace->id,
        'property_id' => $this->lease->property_id,
        'property_unit_id' => $this->lease->property_unit_id,
        'owner_profile_id' => $this->lease->owner_profile_id,
        'client_profile_id' => $this->lease->client_profile_id,
        'branch_id' => $this->lease->branch_id,
        'status' => 'active',
        'start_date' => now()->addYears(2)->toDateString(),
        'end_date' => now()->addYears(3)->toDateString(),
        'duration_months' => 12,
        'monthly_rent' => '1000.00',
    ]);
})->throws(Exception::class);

it('refuses a duplicate external payment reference per method at the engine level', function () {
    $payment = Payment::query()->whereNotNull('external_reference')->firstOrFail();

    Payment::query()->create([
        'workspace_id' => $payment->workspace_id,
        'branch_id' => $payment->branch_id,
        'lease_id' => $payment->lease_id,
        'client_profile_id' => $payment->client_profile_id,
        'receipt_number' => 'RCP-DUP-'.random_int(100000, 999999),
        'type' => 'payment',
        'amount' => '1.00',
        'method' => $payment->method->value,
        'external_reference' => $payment->external_reference,
        'paid_at' => $payment->paid_at,
        'recorded_by_user_id' => $payment->recorded_by_user_id,
    ]);
})->throws(Exception::class);

it('refuses a duplicate live rent schedule per (lease, period, kind) at the engine level', function () {
    $schedule = DB::table('rent_schedules')->where('lease_id', $this->lease->id)->firstOrFail();

    DB::table('rent_schedules')->insert([
        'workspace_id' => $schedule->workspace_id,
        'lease_id' => $schedule->lease_id,
        'period_month' => $schedule->period_month,
        'charge_kind' => $schedule->charge_kind,
        'due_date' => $schedule->due_date,
        'amount' => '1.00',
        'status' => 'pending',
        'generated_from' => 'activation',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
})->throws(Exception::class);

it('refuses a duplicate live payout per (lease, period) at the engine level', function () {
    $payout = DB::table('owner_payouts')->where('lease_id', $this->lease->id)->firstOrFail();

    DB::table('owner_payouts')->insert([
        'workspace_id' => $payout->workspace_id,
        'lease_id' => $payout->lease_id,
        'period_month' => $payout->period_month,
        'payout_reference' => 'PYT-DUP-'.random_int(100000, 999999),
        'gross_rent' => '1.00',
        'fees_total' => '0.00',
        'net_amount' => '1.00',
        'currency_code' => 'MVR',
        'status' => 'calculated',
        'calculated_by_user_id' => $payout->calculated_by_user_id ?? null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
})->throws(Exception::class);
