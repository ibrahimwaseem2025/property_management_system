<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/**
 * Phase R9 — the index-sanity check on the hot paths (the EXPLAIN pass).
 * SQLite's EXPLAIN QUERY PLAN is the honest engine answer for the test
 * driver; the seeded volume makes every plan meaningful (a SCAN on a
 * populated table means the query will not scale into production).
 */
beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
});

function planOf(string $sql): string
{
    return collect(DB::select('EXPLAIN QUERY PLAN '.$sql))
        ->pluck('detail')->implode(' | ');
}

it('serves the maintenance triage board from an index, not a scan', function () {
    $plan = planOf('SELECT * FROM maintenance_requests '
        ."WHERE workspace_id = 1 AND branch_id = 1 AND status = 'submitted' AND priority = 'high'");

    expect($plan)->toContain('USING INDEX')
        ->not->toContain('SCAN maintenance_requests');
});

it('serves the mediated-context lookup from an index', function () {
    $plan = planOf("SELECT * FROM conversations WHERE context_type = 'lease' AND context_id = 1");

    expect($plan)->toContain('USING INDEX')
        ->not->toContain('SCAN conversations');
});

it('serves the delivery-log recipient reads from an index', function () {
    $plan = planOf('SELECT * FROM notification_delivery_logs WHERE recipient_user_id = 1 ORDER BY created_at DESC');

    expect($plan)->toContain('USING INDEX');
});

it('serves the per-lease ledger reads from an index', function () {
    $plan = planOf('SELECT * FROM payments WHERE workspace_id = 1 AND lease_id = 1 ORDER BY paid_at');

    expect($plan)->toContain('USING INDEX')
        ->not->toContain('SCAN payments');
});

it('serves the schedule due-date sweep from an index', function () {
    $plan = planOf("SELECT * FROM rent_schedules WHERE due_date >= '2026-01-01' AND status = 'pending'");

    expect($plan)->toContain('USING INDEX')
        ->not->toContain('SCAN rent_schedules');
});

it('serves the lease listing-context reads from an index', function () {
    // The workspace context is always in the query (BelongsToWorkspace's
    // global scope) — the index is (workspace_id, property_unit_id, …).
    $plan = planOf("SELECT * FROM property_listings WHERE workspace_id = 1 AND property_unit_id = 1 AND availability_status = 'available'");

    expect($plan)->toContain('USING INDEX')
        ->not->toContain('SCAN property_listings');
});
