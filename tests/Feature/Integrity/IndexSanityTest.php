<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\Feature\Integrity\CatalogInspection;

/**
 * Phase R9 — the index-sanity check on the hot paths (the EXPLAIN pass).
 * The seeded volume makes every plan meaningful (a full scan on a
 * populated table means the query will not scale into production).
 *
 * H1.2 — the plan reader is engine-agnostic (`CatalogInspection`):
 * `EXPLAIN QUERY PLAN` on SQLite, `EXPLAIN (FORMAT JSON)` on PostgreSQL;
 * the equivalent assertion on both engines is "the read is index-served,
 * never a full scan of the target table".
 */
beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
});

/**
 * The plan for one SELECT, with the PostgreSQL planner forced to choose an
 * index when one is usable: rows inserted inside the test transaction have
 * no planner statistics yet (reltuples = 0), so the planner would
 * otherwise prefer a Seq Scan regardless of the indexes. Disabling seq
 * scan makes the assertion deterministic AND meaningful — it fails exactly
 * when no usable index exists for the read. SQLite's EXPLAIN QUERY PLAN
 * is deterministic without it.
 */
function indexedPlanOf(string $sql): string
{
    if (CatalogInspection::isPgsql()) {
        DB::statement('SET enable_seqscan = off');
        try {
            return CatalogInspection::explainPlan($sql);
        } finally {
            DB::statement('SET enable_seqscan = on');
        }
    }

    return CatalogInspection::explainPlan($sql);
}

it('serves the maintenance triage board from an index, not a scan', function () {
    $plan = indexedPlanOf('SELECT * FROM maintenance_requests '
        ."WHERE workspace_id = 1 AND branch_id = 1 AND status = 'submitted' AND priority = 'high'");

    expect(CatalogInspection::planIsIndexServed($plan))->toBeTrue()
        ->and(CatalogInspection::planFullScans($plan, 'maintenance_requests'))->toBeFalse();
});

it('serves the mediated-context lookup from an index', function () {
    $plan = indexedPlanOf("SELECT * FROM conversations WHERE context_type = 'lease' AND context_id = 1");

    expect(CatalogInspection::planIsIndexServed($plan))->toBeTrue()
        ->and(CatalogInspection::planFullScans($plan, 'conversations'))->toBeFalse();
});

it('serves the delivery-log recipient reads from an index', function () {
    $plan = indexedPlanOf('SELECT * FROM notification_delivery_logs WHERE recipient_user_id = 1 ORDER BY created_at DESC');

    expect(CatalogInspection::planIsIndexServed($plan))->toBeTrue()
        ->and(CatalogInspection::planFullScans($plan, 'notification_delivery_logs'))->toBeFalse();
});

it('serves the per-lease ledger reads from an index', function () {
    $plan = indexedPlanOf('SELECT * FROM payments WHERE workspace_id = 1 AND lease_id = 1 ORDER BY paid_at');

    expect(CatalogInspection::planIsIndexServed($plan))->toBeTrue()
        ->and(CatalogInspection::planFullScans($plan, 'payments'))->toBeFalse();
});

it('serves the schedule due-date sweep from an index', function () {
    $plan = indexedPlanOf("SELECT * FROM rent_schedules WHERE due_date >= '2026-01-01' AND status = 'pending'");

    expect(CatalogInspection::planIsIndexServed($plan))->toBeTrue()
        ->and(CatalogInspection::planFullScans($plan, 'rent_schedules'))->toBeFalse();
});

it('serves the lease listing-context reads from an index', function () {
    // The workspace context is always in the query (BelongsToWorkspace's
    // global scope) — the index is (workspace_id, property_unit_id, …).
    $plan = indexedPlanOf("SELECT * FROM property_listings WHERE workspace_id = 1 AND property_unit_id = 1 AND availability_status = 'available'");

    expect(CatalogInspection::planIsIndexServed($plan))->toBeTrue()
        ->and(CatalogInspection::planFullScans($plan, 'property_listings'))->toBeFalse();
});
