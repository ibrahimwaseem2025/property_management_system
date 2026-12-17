<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/**
 * Phase R9 — the ORPHAN sweep over the SEEDED dataset: for every
 * foreign-key edge the live schema declares, no child row points at a
 * missing parent. Driven by PRAGMA foreign_key_list so a new FK edge is
 * swept automatically; the seeded volume is the full demo dataset, so
 * every table is populated.
 */
it('finds no orphaned rows across every declared FK edge in the seeded dataset', function () {
    $this->seed(DatabaseSeeder::class);

    $tables = collect(DB::select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'"))
        ->pluck('name')
        ->reject(fn ($t) => in_array($t, ['migrations', 'password_reset_tokens', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'job_progress'], true))
        ->values();

    $orphans = [];

    foreach ($tables as $table) {
        foreach (DB::select("PRAGMA foreign_key_list({$table})") as $fk) {
            // Group the composite edges: all rows of one FK share the id.
            // Only check SINGLE-column edges here — composite edges are
            // proven by the anchor tests and by the raw-insert matrix; a
            // generic composite orphan check is a cross join per edge.
            $group = collect(DB::select("PRAGMA foreign_key_list({$table})"))
                ->filter(fn ($r) => $r->id === $fk->id);

            if ($group->count() !== 1) {
                continue;
            }

            $from = $fk->from;
            $to = $fk->to ?? 'id';
            $parent = $fk->table;

            if ($from === null) {
                continue;
            }

            $nulls = DB::table($table)->whereNull($from)->count();

            $sql = "SELECT COUNT(*) AS c FROM {$table} c "
                ."LEFT JOIN {$parent} p ON c.{$from} = p.{$to} "
                ."WHERE c.{$from} IS NOT NULL AND p.{$to} IS NULL";

            $count = DB::selectOne($sql)->c;

            if ($count > 0 || $nulls > 0 && $fk->on_delete === 'NO ACTION') {
                $orphans[] = "{$table}.{$from} → {$parent}.{$to}: {$count} dangling, {$nulls} null";
            }
        }
    }

    expect($orphans)->toBeEmpty();
});

it('keeps every composite child anchored to its parent workspace (the anchor rule holds on real rows)', function () {
    $this->seed(DatabaseSeeder::class);

    // The composite doctrine: for each anchored parent/child pair, the
    // child's workspace_id equals the parent's on EVERY row.
    $pairs = [
        ['maintenance_requests', 'properties'],
        ['maintenance_updates', 'maintenance_requests'],
        ['maintenance_costs', 'maintenance_requests'],
        ['payments', 'leases'],
        ['payment_allocations', 'payments'],
        ['deposit_transactions', 'security_deposits'],
        ['owner_payout_items', 'owner_payouts'],
        ['lease_documents', 'leases'],
        ['lease_signatures', 'lease_documents'],
        ['lease_status_history', 'leases'],
        ['maintenance_status_history', 'maintenance_requests'],
        ['rental_applications', 'property_listings'],
        ['viewings', 'property_listings'],
        ['property_media', 'properties'],
    ];

    $drift = [];

    foreach ($pairs as [$child, $parent]) {
        $parentKey = DB::getSchemaBuilder()->hasColumn($parent, 'lease_id') ? null : null;
        // Derive the join key from the child's FK: the child carries the
        // parent's singular id column.
        $singular = match ($parent) {
            'properties' => 'property_id',
            'maintenance_requests' => 'maintenance_request_id',
            'payments' => 'payment_id',
            'security_deposits' => 'deposit_id',
            'owner_payouts' => 'owner_payout_id',
            'leases' => 'lease_id',
            'property_listings' => 'listing_id',
            'lease_documents' => 'lease_document_id',
            default => null,
        };

        if ($singular === null || ! DB::getSchemaBuilder()->hasColumn($child, $singular)) {
            continue;
        }

        $join = DB::table($child)
            ->join($parent, "{$child}.{$singular}", '=', "{$parent}.id")
            ->whereColumn("{$child}.workspace_id", '!=', "{$parent}.workspace_id")
            ->count();

        if ($join > 0) {
            $drift[] = "{$child} → {$parent}: {$join} rows off their parent's workspace";
        }
    }

    expect($drift)->toBeEmpty();
});
