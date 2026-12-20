<?php

declare(strict_types=1);

namespace Tests\Feature\Integrity;

use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * H1.2 — engine-agnostic catalog introspection for the integrity suites.
 *
 * PRAGMA on SQLite, `pg_catalog` / `information_schema` on PostgreSQL —
 * equivalent answers behind one API, so every schema-doctrine assertion
 * runs unchanged on both engines (H1.5: the full suite must pass on each).
 *
 * Class (not a test file): autoloaded via the `Tests\` PSR-4 mapping.
 */
final class CatalogInspection
{
    public static function isPgsql(): bool
    {
        return DB::connection()->getDriverName() === 'pgsql';
    }

    /**
     * The workspace-anchored business tables (the R1–R8 doctrine; kit tables
     * like users/workspaces/conversations/file_items are NOT workspace-scoped
     * and are deliberately absent).
     *
     * @return list<string>
     */
    public static function anchoredBusinessTables(): array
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

    /**
     * The R9-D1 exception edges that REMAIN single-column on SQLite (the
     * registered deviation). After the H1.4 PostgreSQL hardening, zero
     * single-column edges to anchored parents remain on PostgreSQL — the
     * driver-conditional assertion consumes an empty list there.
     *
     * @return list<string>
     */
    public static function compositeExceptions(): array
    {
        return [
            'property_registration_history → property_registrations',
        ];
    }

    /**
     * Tables skipped by the orphan sweep (framework/infra tables whose
     * relations are kit-owned, not doctrine-owned).
     *
     * @return list<string>
     */
    public static function sweepSkippedTables(): array
    {
        return [
            'migrations', 'password_reset_tokens', 'sessions', 'cache',
            'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'job_progress',
        ];
    }

    /** @return Collection<int, string> user table names */
    public static function tableNames(): Collection
    {
        return self::isPgsql()
            ? collect(DB::select("SELECT tablename AS name FROM pg_tables WHERE schemaname = 'public'"))->pluck('name')
            : collect(DB::select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'"))->pluck('name');
    }

    /** @return Collection<int, string> column names in declaration order */
    public static function columnNames(string $table): Collection
    {
        return self::isPgsql()
            ? collect(DB::select(
                'SELECT column_name AS name FROM information_schema.columns
                  WHERE table_schema = ? AND table_name = ?
                  ORDER BY ordinal_position',
                ['public', $table],
            ))->pluck('name')
            : collect(DB::select("PRAGMA table_info('{$table}')"))->pluck('name');
    }

    /**
     * Every UNIQUE index on the table as a list of column-name sets.
     * Covers both unique constraints (the anchors) and partial unique
     * indexes.
     *
     * @return Collection<int, list<string>>
     */
    public static function uniqueIndexColumnSets(string $table): Collection
    {
        if (! self::isPgsql()) {
            return collect(DB::select("PRAGMA index_list('{$table}')"))
                ->filter(fn ($row) => (bool) $row->unique)
                ->map(fn ($row) => collect(DB::select("PRAGMA index_info('{$row->name}')"))
                    ->pluck('name')->all())
                ->values();
        }

        // array_to_string keeps the PDO round-trip a plain string.
        return collect(DB::select(
            "SELECT array_to_string((SELECT array_agg(att.attname ORDER BY ord.n)
                                       FROM unnest(ix0.indkey) WITH ORDINALITY AS ord(attnum, n)
                                       JOIN pg_attribute att ON att.attrelid = ix0.indrelid
                                      AND att.attnum = ord.attnum), ',') AS cols
               FROM pg_index ix0
              WHERE ix0.indrelid = ?::regclass AND ix0.indisunique",
            [$table],
        ))->pluck('cols')->map(fn ($cols) => explode(',', (string) $cols))->values();
    }

    /**
     * Every index on the table (unique or not) as column-name sets — for
     * index-coverage assertions that do not care about uniqueness.
     *
     * @return Collection<int, list<string>>
     */
    public static function allIndexColumnSets(string $table): Collection
    {
        if (! self::isPgsql()) {
            return collect(DB::select("PRAGMA index_list('{$table}')"))
                ->map(fn ($row) => collect(DB::select("PRAGMA index_info('{$row->name}')"))
                    ->pluck('name')->all())
                ->values();
        }

        return collect(DB::select(
            "SELECT array_to_string((SELECT array_agg(att.attname ORDER BY ord.n)
                                       FROM unnest(ix0.indkey) WITH ORDINALITY AS ord(attnum, n)
                                       JOIN pg_attribute att ON att.attrelid = ix0.indrelid
                                      AND att.attnum = ord.attnum), ',') AS cols
               FROM pg_index ix0
              WHERE ix0.indrelid = ?::regclass",
            [$table],
        ))->pluck('cols')->map(fn ($cols) => explode(',', (string) $cols))->values();
    }

    /**
     * Index name => definition text for every index on the table (the
     * definition carries the WHERE clause for partial indexes on both
     * engines).
     *
     * @return Collection<string, string>
     */
    public static function indexDefinitions(string $table): Collection
    {
        return self::isPgsql()
            ? collect(DB::select(
                "SELECT indexname AS name, indexdef AS sql FROM pg_indexes
                  WHERE schemaname = 'public' AND tablename = ?",
                [$table],
            ))->pluck('sql', 'name')
            : collect(DB::select(
                'SELECT name, sql FROM sqlite_master WHERE type = ? AND tbl_name = ?',
                ['index', $table],
            ))->pluck('sql', 'name');
    }

    /**
     * The table's foreign-key edges. `columns`/`parent_columns` are lists
     * (composite edges return more than one column); `on_delete`/`on_update`
     * use SQLite's vocabulary on both engines.
     *
     * @return Collection<int, array{name: string, columns: list<string>, parent: string, parent_columns: list<string>, on_delete: string, on_update: string}>
     */
    public static function foreignKeyEdges(string $table): Collection
    {
        if (! self::isPgsql()) {
            return collect(DB::select("PRAGMA foreign_key_list({$table})"))
                ->groupBy('id')
                ->values()
                ->map(function ($group) {
                    $first = $group->first();

                    return [
                        'name' => 'fk_'.$first->id,
                        'columns' => $group->pluck('from')->all(),
                        'parent' => (string) $first->table,
                        'parent_columns' => $group->pluck('to')->map(fn ($to) => $to ?? 'id')->all(),
                        'on_delete' => (string) $first->on_delete,
                        'on_update' => (string) $first->on_update,
                    ];
                });
        }

        $actions = ['a' => 'NO ACTION', 'r' => 'RESTRICT', 'c' => 'CASCADE', 'n' => 'SET NULL', 'd' => 'SET DEFAULT'];

        return collect(DB::select(
            "SELECT con.conname AS name,
                    array_to_string((SELECT array_agg(att.attname ORDER BY ord.n)
                                       FROM unnest(con.conkey) WITH ORDINALITY AS ord(attnum, n)
                                       JOIN pg_attribute att ON att.attrelid = con.conrelid
                                      AND att.attnum = ord.attnum), ',') AS columns,
                    ref.relname AS parent,
                    array_to_string((SELECT array_agg(att.attname ORDER BY ord.n)
                                       FROM unnest(con.confkey) WITH ORDINALITY AS ord(attnum, n)
                                       JOIN pg_attribute att ON att.attrelid = con.confrelid
                                      AND att.attnum = ord.attnum), ',') AS parent_columns,
                    con.confdeltype AS del, con.confupdtype AS upd
               FROM pg_constraint con
               JOIN pg_class ref ON ref.oid = con.confrelid
              WHERE con.conrelid = ?::regclass AND con.contype = 'f'",
            [$table],
        ))->map(function ($row) use ($actions) {
            return [
                'name' => (string) $row->name,
                'columns' => explode(',', (string) $row->columns),
                'parent' => (string) $row->parent,
                'parent_columns' => explode(',', (string) $row->parent_columns),
                'on_delete' => $actions[$row->del] ?? (string) $row->del,
                'on_update' => $actions[$row->upd] ?? (string) $row->upd,
            ];
        })->values();
    }

    /** Query-plan text for the statement (single SELECT). */
    public static function explainPlan(string $sql): string
    {
        if (! self::isPgsql()) {
            return collect(DB::select('EXPLAIN QUERY PLAN '.$sql))
                ->pluck('detail')->implode(' | ');
        }

        $rows = DB::select('EXPLAIN (FORMAT JSON) '.$sql);
        $plan = json_decode($rows[0]->{'QUERY PLAN'}, true);

        $lines = [];
        $walk = function (array $node) use (&$walk, &$lines): void {
            $line = (string) $node['Node Type']
                .(isset($node['Relation Name']) ? ' on '.$node['Relation Name'] : '')
                .(isset($node['Index Name']) ? ' using '.$node['Index Name'] : '');
            $lines[] = $line;

            foreach ($node['Plans'] ?? [] as $child) {
                $walk($child);
            }
        };
        $walk($plan[0]['Plan']);

        return implode(' | ', $lines);
    }

    /** Whether the plan serves the read through an index. */
    public static function planIsIndexServed(string $plan): bool
    {
        return self::isPgsql()
            ? str_contains($plan, 'Index Scan')
                || str_contains($plan, 'Index Only Scan')
                || str_contains($plan, 'Bitmap Index Scan')
            : str_contains($plan, 'USING INDEX');
    }

    /** Whether the plan full-scans the given table. */
    public static function planFullScans(string $plan, string $table): bool
    {
        return self::isPgsql()
            ? str_contains($plan, 'Seq Scan on '.$table)
            : str_contains($plan, 'SCAN '.$table);
    }

    /**
     * Run an operation that is expected to violate a constraint, isolated
     * in a SAVEPOINT so the surrounding RefreshDatabase transaction
     * survives PostgreSQL's abort-on-error semantics (SQLSTATE 25P02 —
     * after ANY failed statement, further commands are ignored until the
     * transaction is rolled back to a savepoint). SQLite honours the same
     * savepoint syntax. Returns the caught QueryException, or null when
     * the operation unexpectedly succeeded.
     */
    public static function probeViolation(callable $operation): ?QueryException
    {
        $savepoint = 'probe_'.str_replace('.', '_', uniqid('', true));

        DB::statement("SAVEPOINT {$savepoint}");

        try {
            $operation();

            return null;
        } catch (QueryException $exception) {
            return $exception;
        } finally {
            DB::statement("ROLLBACK TO SAVEPOINT {$savepoint}");
            DB::statement("RELEASE SAVEPOINT {$savepoint}");
        }
    }
}
