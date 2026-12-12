<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * property_ownerships — the authoritative dated ownership record and history
 * (FINAL-INTEGRATED-SCHEMA §2.3.5), multi-owner capable. `valid_until` NULL
 * = current ownership; superseded rows are kept forever (history rule).
 *
 * Percentage bounds are enforced by CHECK constraints where the engine
 * supports them (PostgreSQL, SQLite ≥ 3.31) AND by the writing services:
 * percentage > 0 and ≤ 100 when supplied, `valid_until > valid_from`.
 * The per-property sum of active shares ≤ 100 % is a service invariant.
 *
 * Both references are workspace-safe composite FKs (RESTRICT) — an
 * ownership row physically cannot mix workspaces, and it keeps its property
 * and owner alive (no history loss through deletes).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('property_ownerships', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('property_id');
            $table->unsignedBigInteger('owner_profile_id');
            $table->decimal('ownership_percentage', 5, 2)->nullable();
            $table->date('valid_from');
            $table->date('valid_until')->nullable();
            $table->string('ownership_reference', 100)->nullable();
            $table->string('verification_status', 30)->default('unverified');
            $table->foreignId('recorded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['workspace_id', 'id']);
            $table->foreign(['workspace_id', 'property_id'], 'property_ownerships_workspace_property_fk')
                ->references(['workspace_id', 'id'])
                ->on('properties')
                ->restrictOnDelete();
            $table->foreign(['workspace_id', 'owner_profile_id'], 'property_ownerships_workspace_owner_fk')
                ->references(['workspace_id', 'id'])
                ->on('owner_profiles')
                ->restrictOnDelete();

            $table->index(['workspace_id', 'property_id', 'valid_from']);
            $table->index(['workspace_id', 'owner_profile_id']);
        });

        // Percentage bounds + date ordering — dual-engine enforcement.
        // PostgreSQL: native CHECK constraints ("CHECK where supported").
        // SQLite cannot ALTER TABLE ADD CONSTRAINT, so the same rules are
        // installed as BEFORE INSERT/UPDATE triggers that RAISE(ABORT) —
        // raw violations throw QueryException on BOTH engines.
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE property_ownerships ADD CONSTRAINT property_ownerships_percentage_range_check CHECK (ownership_percentage IS NULL OR (ownership_percentage > 0 AND ownership_percentage <= 100))');
            DB::statement('ALTER TABLE property_ownerships ADD CONSTRAINT property_ownerships_valid_range_check CHECK (valid_until IS NULL OR valid_until > valid_from)');
        } else {
            DB::statement(<<<'SQL'
                CREATE TRIGGER property_ownerships_percentage_insert_check
                BEFORE INSERT ON "property_ownerships"
                FOR EACH ROW WHEN NEW."ownership_percentage" IS NOT NULL
                    AND (NEW."ownership_percentage" <= 0 OR NEW."ownership_percentage" > 100)
                BEGIN SELECT RAISE(ABORT, 'ownership_percentage must be > 0 and <= 100'); END
            SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER property_ownerships_percentage_update_check
                BEFORE UPDATE ON "property_ownerships"
                FOR EACH ROW WHEN NEW."ownership_percentage" IS NOT NULL
                    AND (NEW."ownership_percentage" <= 0 OR NEW."ownership_percentage" > 100)
                BEGIN SELECT RAISE(ABORT, 'ownership_percentage must be > 0 and <= 100'); END
            SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER property_ownerships_valid_range_insert_check
                BEFORE INSERT ON "property_ownerships"
                FOR EACH ROW WHEN NEW."valid_until" IS NOT NULL
                    AND NEW."valid_until" <= NEW."valid_from"
                BEGIN SELECT RAISE(ABORT, 'valid_until must be after valid_from'); END
            SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER property_ownerships_valid_range_update_check
                BEFORE UPDATE ON "property_ownerships"
                FOR EACH ROW WHEN NEW."valid_until" IS NOT NULL
                    AND NEW."valid_until" <= NEW."valid_from"
                BEGIN SELECT RAISE(ABORT, 'valid_until must be after valid_from'); END
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE property_ownerships DROP CONSTRAINT IF EXISTS property_ownerships_percentage_range_check');
            DB::statement('ALTER TABLE property_ownerships DROP CONSTRAINT IF EXISTS property_ownerships_valid_range_check');
        } else {
            DB::statement('DROP TRIGGER IF EXISTS property_ownerships_percentage_insert_check');
            DB::statement('DROP TRIGGER IF EXISTS property_ownerships_percentage_update_check');
            DB::statement('DROP TRIGGER IF EXISTS property_ownerships_valid_range_insert_check');
            DB::statement('DROP TRIGGER IF EXISTS property_ownerships_valid_range_update_check');
        }

        Schema::dropIfExists('property_ownerships');
    }
};
