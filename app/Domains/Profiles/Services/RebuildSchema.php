<?php

declare(strict_types=1);

namespace App\Domains\Profiles\Services;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Table-rebuild helper for the R1 profile migrations.
 *
 * SQLite cannot ALTER or DROP a foreign key / unique constraint, so the
 * profile rebuilds use the copy-swap pattern: create `<table>_new` with the
 * target shape, copy the surviving columns across, drop the old table and
 * rename. The helper exists so every rebuild runs through ONE reviewed code
 * path (and so down() is the exact mirror of up()).
 *
 * Migrations wrap each rebuild in their own transaction (Laravel's default),
 * so a failing copy-swap leaves the original table untouched.
 */
final class RebuildSchema
{
    public static function isSqlite(): bool
    {
        return DB::connection()->getDriverName() === 'sqlite';
    }

    /**
     * Rebuild a table to the shape built by `$createNew`, carrying over
     * `$copyColumns`.
     *
     * SQLite index/constraint names are GLOBAL (not per-table) and survive
     * `ALTER TABLE RENAME TO` — so a naive create-`_new`-then-rename swap
     * collides with the names already held by the current table when the
     * two shapes reuse the canonical names (as augment → finalize do). The
     * safe sequence therefore never reuses a name while the old table
     * lives:
     *
     *   1. create `<table>_backup` (plain columns, no indexes)
     *   2. copy the rows across
     *   3. drop the original (releases every constraint name)
     *   4. create `<table>` with the new shape
     *   5. copy the surviving columns back
     *   6. drop the backup
     *
     * Migrations wrap each rebuild in their own transaction (Laravel's
     * default), so a failure at any step restores the original table.
     *
     * @param  array<int, string>|null  $copyColumns  null = SELECT * (all
     *                                                shared columns are carried over by name)
     */
    public static function copySwap(string $table, \Closure $createNew, ?array $copyColumns = null): void
    {
        $backup = $table.'_backup';

        Schema::dropIfExists($backup);
        Schema::create($backup, function (Blueprint $blueprint) use ($table, $copyColumns): void {
            // Column list only — deliberately NO constraints/indexes: the
            // whole point of the backup is to release the constraint names.
            $columns = $copyColumns ?? Schema::getColumnListing($table);
            foreach ($columns as $column) {
                $blueprint->string($column)->nullable();
            }
        });

        $sourceColumns = $copyColumns ?? Schema::getColumnListing($table);

        // Only copy columns that exist on both sides (the legacy shape may
        // carry columns the new shape does not keep).
        $shared = array_values(array_intersect($sourceColumns, Schema::getColumnListing($backup)));

        self::copyRows($backup, $table, $shared);
        Schema::drop($table);

        Schema::create($table, function (Blueprint $blueprint) use ($createNew): void {
            $createNew($blueprint);
        });

        $targetColumns = array_values(array_intersect($shared, Schema::getColumnListing($table)));
        self::copyRows($table, $backup, $targetColumns);

        Schema::drop($backup);
    }

    /**
     * INSERT INTO target (cols) SELECT cols FROM source — quoted, engine-
     * portable identifiers only.
     *
     * @param  array<int, string>  $columns
     */
    private static function copyRows(string $target, string $source, array $columns): void
    {
        if ($columns === []) {
            return;
        }

        $list = implode(', ', array_map(static fn (string $column): string => '"'.$column.'"', $columns));

        DB::statement("INSERT INTO \"{$target}\" ({$list}) SELECT {$list} FROM \"{$source}\"");
    }

    /**
     * Drop a named constraint on PostgreSQL, tolerating absence (idempotent
     * re-runs and driver-guarded rollbacks).
     */
    public static function dropPgConstraint(string $table, string $constraint): void
    {
        DB::statement(sprintf('ALTER TABLE "%s" DROP CONSTRAINT IF EXISTS "%s"', $table, $constraint));
    }
}
