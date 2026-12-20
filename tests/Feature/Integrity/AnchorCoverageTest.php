<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\Feature\Integrity\CatalogInspection;

/**
 * Phase R9 — the ANCHOR + composite-FK coverage check (the R3-D7
 * doctrine, proven against the LIVE schema): every workspace-scoped
 * business table carries the `UNIQUE(workspace_id, id)` anchor, and every
 * cross-entity reference to an anchor-bearing parent is COMPOSITE (the
 * child carries the parent's workspace so a row can never point across
 * the tenant line).
 *
 * H1.2 — introspection is engine-agnostic (`CatalogInspection`):
 * PRAGMA on SQLite, pg_catalog on PostgreSQL — the same assertions run
 * on both engines (H1.5).
 *
 * The composite rule carries ONE registered SQLite deviation (the
 * R9-D1 exception list, `CatalogInspection::compositeExceptions()`).
 * On PostgreSQL the H1.4 hardening converted the last edge, so the
 * exception list is empty there by driver-conditional assertion.
 */
beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
});

it('anchors every workspace-scoped business table with UNIQUE(workspace_id, id)', function () {
    $unanchored = [];

    foreach (CatalogInspection::anchoredBusinessTables() as $table) {
        if (! DB::getSchemaBuilder()->hasTable($table)) {
            $unanchored[] = $table.' (missing table)';

            continue;
        }

        $anchored = CatalogInspection::uniqueIndexColumnSets($table)
            ->contains(fn (array $columns) => $columns === ['workspace_id', 'id']);

        if (! $anchored) {
            $unanchored[] = $table;
        }
    }

    expect(implode(', ', $unanchored))->toBe('');
});

/**
 * Child → parent pairs that MUST be composite (the parent is
 * workspace-anchored). Generated from the live schema's FK edges,
 * filtered to the anchor-bearing parents.
 */
it('makes every cross-entity FK to an anchored parent composite (no cross-workspace reference is possible)', function () {
    $anchored = collect(CatalogInspection::anchoredBusinessTables());
    $exceptions = CatalogInspection::isPgsql() ? [] : CatalogInspection::compositeExceptions();
    $violations = [];

    foreach ($anchored as $child) {
        if (! DB::getSchemaBuilder()->hasTable($child)) {
            continue;
        }

        foreach (CatalogInspection::foreignKeyEdges($child) as $edge) {
            $parent = $edge['parent'];

            // Cross-entity references (skip self-references and the kit
            // tables: users/workspaces are global rows; branches and
            // file_items ride their own dedicated assertions).
            if ($parent === $child || in_array($parent, ['users', 'workspaces', 'branches', 'file_items'], true)) {
                continue;
            }

            if (! $anchored->contains($parent)) {
                continue;
            }

            // Composite means workspace_id is part of the FK columns.
            if (! in_array('workspace_id', $edge['columns'], true)
                && ! in_array("{$child} → {$parent}", $exceptions, true)) {
                $violations[] = "{$child} → {$parent} (".implode(',', $edge['columns']).')';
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
        $composite = CatalogInspection::foreignKeyEdges($child)
            ->contains(function (array $edge): bool {
                return in_array('workspace_id', $edge['columns'], true)
                    && in_array('branch_id', $edge['columns'], true);
            });

        if (! $composite) {
            // Only a violation if the table actually references branches.
            $referencesBranches = CatalogInspection::columnNames($child)->contains('branch_id');

            if ($referencesBranches) {
                $violations[] = $child;
            }
        }
    }

    expect(implode(' | ', $violations))->toBe('');
});
