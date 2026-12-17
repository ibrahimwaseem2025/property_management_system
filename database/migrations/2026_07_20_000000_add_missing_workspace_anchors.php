<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase R9 — the integrity sweep found four workspace-scoped tables
 * whose migrations omitted the `UNIQUE(workspace_id, id)` anchor the
 * doctrine (R3-D7) and the phase docs themselves claim (the R6 doc
 * asserts the anchor for lease_parties verbatim). The anchor is ADDITIVE
 * and zero-risk: `id` is the PK, so (workspace_id, id) is unique by
 * construction — the index only makes the isolation rule explicit for
 * the composite-FK joins that read these tables.
 *
 *   - property_registration_history (R2)
 *   - property_matches (R4)
 *   - lease_parties (R6)
 *   - lease_signatures (R6)
 *
 * The single-column FK edges the sweep also exposed
 * (registration_history → registrations, matches → several parents,
 * parties/signatures → leases) are recorded as R9-D1 deviations — the
 * writers are lifecycle-exclusive and stamp workspace_id consistently
 * (the R9 orphan + workspace-drift sweep proves the rows); converting
 * those edges to composite FKs requires SQLite table rebuilds and stays
 * with the later-hardening workstream.
 */
return new class extends Migration
{
    /** @var array<int, string> */
    private const TABLES = [
        'property_registration_history',
        'property_matches',
        'lease_parties',
        'lease_signatures',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $t): void {
                $t->unique(['workspace_id', 'id']);
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $t): void {
                $t->dropUnique(['workspace_id', 'id']);
            });
        }
    }
};
