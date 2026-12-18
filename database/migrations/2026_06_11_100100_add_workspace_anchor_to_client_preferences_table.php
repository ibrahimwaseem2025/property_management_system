<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Legacy anchor migration, kept for databases that already recorded it.
 *
 * The anchor `UNIQUE(workspace_id, id)` on `client_preferences` is now
 * created earlier by `2026_06_11_000150_add_workspace_anchor_to_client_preferences_table`
 * so that R4's `match_runs` and `property_matches` composite FKs can be
 * created after it. This up() is idempotent for fresh installs.
 *
 * Rollback ownership: this migration sorts AFTER the child tables, so its
 * down() runs BEFORE they are dropped. Dropping the anchor here would fail
 * on PostgreSQL (dependent FK constraint) and would break the children on
 * SQLite. The drop is owned by `000150::down()`, which runs last in the
 * normal rollback order. This down() is intentionally a no-op.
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
        // No-op by design — see the class docblock.
    }
};
