<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the workspace-safety anchor `UNIQUE(workspace_id, id)` to
 * `client_preferences` BEFORE the R4 tables that reference it.
 *
 * R4's `match_runs` (000200) and `property_matches` (000300) declare
 * composite workspace-safe FKs to `client_preferences(workspace_id, id)`.
 * PostgreSQL requires a matching unique constraint to exist when the FK is
 * created, so the anchor must be in place before those migrations run.
 *
 * This migration OWNS the anchor. The later `100100` migration is kept as
 * an idempotent no-op for databases that already recorded it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasIndex('client_preferences', ['workspace_id', 'id'], 'unique')) {
            return;
        }

        Schema::table('client_preferences', function (Blueprint $table): void {
            $table->unique(['workspace_id', 'id']);
        });
    }

    public function down(): void
    {
        // Never drop the anchor while a dependent composite FK still
        // exists. In the normal rollback order the children (property_matches
        // and match_runs) are dropped first, so this guard is only a safety
        // net against partial or manual rollbacks.
        if (Schema::hasTable('match_runs') || Schema::hasTable('property_matches')) {
            return;
        }

        if (! Schema::hasIndex('client_preferences', ['workspace_id', 'id'], 'unique')) {
            return;
        }

        Schema::table('client_preferences', function (Blueprint $table): void {
            $table->dropUnique(['workspace_id', 'id']);
        });
    }
};
