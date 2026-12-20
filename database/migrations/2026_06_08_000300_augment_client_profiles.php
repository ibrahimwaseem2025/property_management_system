<?php

declare(strict_types=1);

use App\Domains\Profiles\Services\RebuildSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Client profiles — hardened rebuild (master blueprint §4.3, implements
 * AD-02/03/05/07; precursor M5 rebased onto geography).
 *
 * Same treatment as owner_profiles (see that migration for the full
 * rationale), plus:
 *  - managed_by_user_id — the staff relationship owner (AR-33): SET NULL,
 *    it is a current assignment, not action evidence.
 *  - nationality_country_id — Phase 01 geography integration (transitional
 *    string nationality stays; backfill best-effort later).
 *  - status vocabulary: pending|active|inactive|blocked.
 *  - preferred_islands stays (transitional free text): it is parsed into
 *    the preference pivots by backfill_client_preferences and RETAINED
 *    until the R4 matching layer is live (see phase log deviation D2).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (RebuildSchema::isSqlite()) {
            RebuildSchema::copySwap('client_profiles', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('workspace_id')->nullable();
                $table->foreign('workspace_id', 'client_profiles_workspace_id_foreign')->references('id')->on('workspaces')->cascadeOnDelete();
                $table->foreignId('user_id');
                $table->foreign('user_id', 'client_profiles_user_id_foreign')->references('id')->on('users')->restrictOnDelete();
                $table->unsignedBigInteger('branch_id')->nullable();
                $table->unsignedBigInteger('identity_registry_id')->nullable();
                $table->foreignId('managed_by_user_id')->nullable();
                $table->foreign('managed_by_user_id', 'client_profiles_managed_by_user_id_foreign')->references('id')->on('users')->nullOnDelete();

                // pending | active | inactive | blocked
                $table->string('status', 15)->default('pending');

                $table->string('phone', 30)->nullable();
                $table->string('alt_phone', 30)->nullable();

                // Demographics. date_of_birth is deliberately NOT searchable
                // and never joins the preference criteria (BR-15).
                $table->date('date_of_birth')->nullable();
                $table->string('nationality', 80)->nullable();
                $table->foreignId('nationality_country_id')->nullable();
                $table->foreign('nationality_country_id', 'client_profiles_nationality_country_id_foreign')->references('id')->on('countries')->restrictOnDelete();
                $table->unsignedInteger('household_size')->nullable();

                // Rental requirements — legacy snapshot columns; the
                // structured client_preferences rows are authoritative once
                // present.
                $table->text('preferred_islands')->nullable();
                $table->unsignedSmallInteger('min_bedrooms')->nullable();
                $table->unsignedSmallInteger('max_bedrooms')->nullable();
                $table->string('furnished', 20)->default('any'); // any | furnished | unfurnished
                $table->decimal('max_rent_budget', 12, 2)->nullable();
                $table->char('currency', 3)->default('MVR');
                $table->text('notes')->nullable();

                $table->timestamp('phone_verified_at')->nullable();
                $table->foreignId('verified_by_user_id')->nullable();
                $table->foreign('verified_by_user_id', 'client_profiles_verified_by_user_id_foreign')->references('id')->on('users')->nullOnDelete();
                $table->timestamp('verified_at')->nullable();

                $table->timestamps();
                $table->softDeletes();

                $table->unique(['workspace_id', 'user_id'], 'client_profiles_workspace_id_user_id_unique');
                $table->unique(['workspace_id', 'id'], 'client_profiles_workspace_id_id_anchor');
                $table->unique('identity_registry_id', 'client_profiles_identity_registry_id_unique');

                $table->foreign(['workspace_id', 'branch_id'], 'client_profiles_workspace_branch_fk')
                    ->references(['workspace_id', 'id'])->on('branches')->restrictOnDelete();
                $table->foreign(['workspace_id', 'identity_registry_id'], 'client_profiles_workspace_registry_fk')
                    ->references(['workspace_id', 'id'])->on('identity_registry')->restrictOnDelete();

                $table->index(['workspace_id', 'status'], 'client_profiles_workspace_id_status_index');
                $table->index(['workspace_id', 'branch_id'], 'client_profiles_workspace_id_branch_id_index');
            }, [
                'id', 'user_id', 'phone', 'alt_phone', 'date_of_birth',
                'nationality', 'household_size', 'preferred_islands',
                'min_bedrooms', 'max_bedrooms', 'furnished', 'max_rent_budget',
                'currency', 'notes', 'created_at', 'updated_at',
            ]);

            return;
        }

        // PostgreSQL: plain ALTERs.
        Schema::table('client_profiles', function (Blueprint $table): void {
            $table->foreignId('workspace_id')->nullable();
            $table->foreign('workspace_id', 'client_profiles_workspace_id_foreign')->references('id')->on('workspaces')->cascadeOnDelete();
            $table->string('status', 15)->default('pending');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('identity_registry_id')->nullable();
            $table->foreignId('managed_by_user_id')->nullable();
            $table->foreign('managed_by_user_id', 'client_profiles_managed_by_user_id_foreign')->references('id')->on('users')->nullOnDelete();
            $table->foreignId('nationality_country_id')->nullable();
            $table->foreign('nationality_country_id', 'client_profiles_nationality_country_id_foreign')->references('id')->on('countries')->restrictOnDelete();
            $table->timestamp('phone_verified_at')->nullable();
            $table->foreignId('verified_by_user_id')->nullable();
            $table->foreign('verified_by_user_id', 'client_profiles_verified_by_user_id_foreign')->references('id')->on('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->softDeletes();
        });

        RebuildSchema::dropPgConstraint('client_profiles', 'client_profiles_user_id_foreign');
        Schema::table('client_profiles', function (Blueprint $table): void {
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
        });

        RebuildSchema::dropPgConstraint('client_profiles', 'client_profiles_user_id_unique');
        Schema::table('client_profiles', function (Blueprint $table): void {
            $table->unique(['workspace_id', 'user_id'], 'client_profiles_workspace_id_user_id_unique');
            $table->unique(['workspace_id', 'id'], 'client_profiles_workspace_id_id_anchor');
            $table->unique('identity_registry_id', 'client_profiles_identity_registry_id_unique');

            $table->foreign(['workspace_id', 'branch_id'], 'client_profiles_workspace_branch_fk')
                ->references(['workspace_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['workspace_id', 'identity_registry_id'], 'client_profiles_workspace_registry_fk')
                ->references(['workspace_id', 'id'])->on('identity_registry')->restrictOnDelete();

            $table->index(['workspace_id', 'status'], 'client_profiles_workspace_id_status_index');
            $table->index(['workspace_id', 'branch_id'], 'client_profiles_workspace_id_branch_id_index');
        });
    }

    public function down(): void
    {
        if (RebuildSchema::isSqlite()) {
            RebuildSchema::copySwap('client_profiles', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id');
                $table->unique('user_id', 'client_profiles_user_id_unique');
                $table->foreign('user_id', 'client_profiles_user_id_foreign')->references('id')->on('users')->cascadeOnDelete();
                $table->string('phone', 30)->nullable();
                $table->string('alt_phone', 30)->nullable();
                $table->date('date_of_birth')->nullable();
                $table->string('nationality', 80)->nullable();
                $table->unsignedInteger('household_size')->nullable();
                $table->text('preferred_islands')->nullable();
                $table->unsignedSmallInteger('min_bedrooms')->nullable();
                $table->unsignedSmallInteger('max_bedrooms')->nullable();
                $table->string('furnished', 20)->default('any');
                $table->decimal('max_rent_budget', 12, 2)->nullable();
                $table->char('currency', 3)->default('MVR');
                $table->text('notes')->nullable();
                $table->timestamps();
            }, [
                'id', 'user_id', 'phone', 'alt_phone', 'date_of_birth',
                'nationality', 'household_size', 'preferred_islands',
                'min_bedrooms', 'max_bedrooms', 'furnished', 'max_rent_budget',
                'currency', 'notes', 'created_at', 'updated_at',
            ]);

            return;
        }

        RebuildSchema::dropPgConstraint('client_profiles', 'client_profiles_workspace_registry_fk');
        RebuildSchema::dropPgConstraint('client_profiles', 'client_profiles_workspace_branch_fk');
        RebuildSchema::dropPgConstraint('client_profiles', 'client_profiles_identity_registry_id_unique');
        RebuildSchema::dropPgConstraint('client_profiles', 'client_profiles_workspace_id_id_anchor');
        RebuildSchema::dropPgConstraint('client_profiles', 'client_profiles_workspace_id_user_id_unique');

        Schema::table('client_profiles', function (Blueprint $table): void {
            $table->dropIndex(['workspace_id', 'status']);
            $table->dropIndex(['workspace_id', 'branch_id']);
            $table->dropForeign(['workspace_id']);
            $table->dropForeign(['managed_by_user_id']);
            $table->dropForeign(['nationality_country_id']);
            $table->dropForeign(['verified_by_user_id']);
            $table->dropColumn([
                'workspace_id', 'status', 'branch_id', 'identity_registry_id',
                'managed_by_user_id', 'nationality_country_id',
                'phone_verified_at', 'verified_by_user_id', 'verified_at', 'deleted_at',
            ]);
            // The finalize_profiles down() (which runs first in a full
            // rollback) already restored client_profiles_user_id_foreign —
            // drop it before re-adding the kit CASCADE shape (H1.5: this
            // replay collision is invisible on SQLite's copy-swap and
            // fatal on PostgreSQL's in-place ALTERs).
            RebuildSchema::dropPgConstraint('client_profiles', 'client_profiles_user_id_foreign');
            $table->unique('user_id', 'client_profiles_user_id_unique');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }
};
