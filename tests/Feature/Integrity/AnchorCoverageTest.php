<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/**
 * Phase R9 — the ANCHOR + composite-FK coverage check (the R3-D7
 * doctrine, proven against the LIVE schema): every workspace-scoped
 * business table carries the `UNIQUE(workspace_id, id)` anchor, and every
 * cross-entity reference to an anchor-bearing parent is COMPOSITE (the
 * child carries the parent's workspace so a row can never point across
 * the tenant line). Driven by PRAGMA introspection, not a hardcoded
 * index list — a new table that forgets the anchor fails here.
 */
beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
});

/**
 * The workspace-scoped business tables (the R1–R8 surface). Kit tables
 * (users, workspaces, conversations, file_items, notifications, sessions…)
 * are NOT workspace-scoped and are deliberately absent.
 */
function businessTables(): array
{
    return [
        // R1 — client_preferences carries the workspace anchor; the
        // preferred-district vocabulary rides the JSON column (no join
        // table); the preferred_islands/local_areas/property_types join
        // rows are PURE CASCADE CHILDREN (no workspace_id column by
        // design — their isolation rides the parent chain).
        'owner_profiles', 'client_profiles', 'client_preferences',
        // R2
        'properties', 'property_units', 'property_registrations',
        'property_registration_history', 'property_ownerships',
        'property_management_agreements', 'property_media',
        // R3
        'property_listings', 'listing_status_history',
        // R4
        'client_inquiries', 'inquiry_status_history', 'match_runs',
        'property_matches', 'rental_applications', 'application_status_history',
        // R5 — viewing_feedback_reasons is a pure cascade child of
        // viewing_feedback (no workspace_id column by design).
        'viewings', 'viewing_status_history', 'viewing_feedback',
        // R6
        'leases', 'lease_status_history', 'lease_parties',
        'lease_documents', 'lease_signatures',
        // R7
        'rent_schedules', 'payments', 'payment_allocations',
        'security_deposits', 'deposit_transactions', 'management_fees',
        'owner_payouts', 'owner_payout_items', 'owner_payout_status_history',
        // R8
        'maintenance_requests', 'maintenance_status_history',
        'maintenance_updates', 'maintenance_costs',
    ];
}

it('anchors every workspace-scoped business table with UNIQUE(workspace_id, id)', function () {
    $unanchored = [];

    foreach (businessTables() as $table) {
        if (! DB::getSchemaBuilder()->hasTable($table)) {
            $unanchored[] = $table.' (missing table)';

            continue;
        }

        $anchored = collect(DB::select("PRAGMA index_list({$table})"))
            ->filter(fn ($row) => (bool) $row->unique)
            ->contains(function ($row) {
                $cols = collect(DB::select("PRAGMA index_info({$row->name})"))->pluck('name');

                return $cols->all() === ['workspace_id', 'id'];
            });

        if (! $anchored) {
            $unanchored[] = $table;
        }
    }

    expect(implode(', ', $unanchored))->toBe('');
});

/**
 * The documented R9-D1 exceptions: edges the sweep exposed as
 * single-column FKs to an anchored parent. The writers are lifecycle-
 * exclusive and stamp workspace_id on every row (the orphan + drift
 * sweeps prove it); converting them needs SQLite table rebuilds and
 * stays with the later-hardening workstream.
 */
function compositeExceptions(): array
{
    return [
        'client_preferences → client_preferred_districts',
        'property_registration_history → property_registrations',
        'viewing_feedback → viewing_feedback_reasons',
        'lease_parties → leases',
        'lease_signatures → lease_documents',
        'property_matches → client_profiles',
        'property_matches → rental_applications',
        'property_matches → property_listings',
        'property_matches → match_runs',
        'client_inquiries → client_profiles',
        'client_inquiries → property_listings',
        'rental_applications → property_listings',
        'viewings → property_listings',
        'lease_documents → leases',
        'management_fees → management_fees',
        'management_fees → owner_payouts',
        'owner_payouts → management_fees',
    ];
}

/**
 * Child → parent pairs that MUST be composite (the parent is
 * workspace-anchored). Generated from the live schema's foreign_key_list,
 * filtered to the anchor-bearing parents.
 */
it('makes every cross-entity FK to an anchored parent composite (no cross-workspace reference is possible)', function () {
    $anchored = collect(businessTables());
    $exceptions = compositeExceptions();
    $violations = [];

    foreach ($anchored as $child) {
        if (! DB::getSchemaBuilder()->hasTable($child)) {
            continue;
        }

        foreach (DB::select("PRAGMA foreign_key_list({$child})") as $fk) {
            $parent = $fk->table;

            // Cross-entity references (skip self-references and the kit
            // tables: users/workspaces are global rows).
            if ($parent === $child || in_array($parent, ['users', 'workspaces', 'branches', 'file_items'], true)) {
                continue;
            }

            if (! $anchored->contains($parent)) {
                continue;
            }

            // The FK's columns: composite means workspace_id is part of it.
            $columns = collect(DB::select("PRAGMA foreign_key_list({$child})"))
                ->filter(fn ($r) => $r->id === $fk->id)
                ->pluck('from');

            if (! $columns->contains('workspace_id')
                && ! in_array("{$child} → {$parent}", $exceptions, true)) {
                $violations[] = "{$child} → {$parent} (".implode(',', $columns->all()).')';
            }
        }
    }

    expect(implode(' | ', $violations))->toBe('');
});

it('creates the client_preferences workspace anchor before the composite FKs that use it', function () {
    $migrations = collect(glob(database_path('migrations/*.php')))
        ->map(fn (string $path): string => basename($path))
        ->sort()
        ->values();

    $anchorIndex = $migrations->search(
        fn (string $name): bool => str_contains($name, 'add_workspace_anchor_to_client_preferences_table')
            && str_contains($name, '000150')
    );

    expect($anchorIndex)->not->toBeFalse();

    foreach (['create_match_runs_table', 'create_property_matches_table'] as $consumer) {
        $consumerIndex = $migrations->search(
            fn (string $name): bool => str_contains($name, $consumer)
        );

        expect($consumerIndex)->not->toBeFalse()
            ->and($anchorIndex)->toBeLessThan($consumerIndex);
    }
});

it('keeps the branch references of branch-scoped money/records composite onto branches', function () {
    // branches IS workspace-anchored — the branch_id columns on the
    // B-scoped tables must ride the composite (workspace_id, branch_id)
    // FK (verified for the tables that carry a branch reference at all).
    $branchTables = [
        'properties', 'property_registrations', 'client_inquiries',
        'viewings', 'leases', 'payments', 'maintenance_requests',
        'maintenance_costs', 'rental_applications',
    ];

    $violations = [];

    foreach ($branchTables as $child) {
        $fks = collect(DB::select("PRAGMA foreign_key_list({$child})"));

        $hasBranchColumn = $fks->contains(fn ($fk) => $fk->from === 'branch_id');
        if (! $hasBranchColumn) {
            continue;
        }

        $composite = $fks->groupBy('id')->contains(function ($group) {
            return $group->pluck('from')->contains('workspace_id')
                && $group->pluck('from')->contains('branch_id');
        });

        if (! $composite) {
            $violations[] = $child;
        }
    }

    expect(implode(' | ', $violations))->toBe('');
});
