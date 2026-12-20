<?php

declare(strict_types=1);

use App\Domains\Profiles\Services\RebuildSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner profiles — hardened rebuild (master blueprint §4.2, implements
 * AD-02/03/05/07; precursor M4 rebased onto geography).
 *
 * Shape changes:
 *  - workspace_id: nullable at this stage (backfilled by the next data
 *    migration, enforced NOT NULL by finalize_profiles) + FK → workspaces
 *    CASCADE. Profiles become workspace-scoped rows: UNIQUE(workspace_id,
 *    user_id) replaces the global user uniqueness — a user MAY hold an
 *    owner profile in several workspaces (AD-03).
 *  - user_id: CASCADE → RESTRICT. Profiles and the history referencing them
 *    outlive account changes; users are banned/anonymised, never
 *    hard-deleted while referenced.
 *  - identity_registry_id + branch_id: composite workspace-safe FKs onto
 *    identity_registry(workspace_id, id) / branches(workspace_id, id) —
 *    cross-workspace references are physically impossible. The registry FK
 *    carries UNIQUE(identity_registry_id): max one owner profile per
 *    identity (AD-05).
 *  - Lifecycle + verification columns: status (pending|active|suspended),
 *    phone_verified_at (BR-14 gate), verified_by/at, deleted_at (AD-07
 *    soft delete).
 *  - bank_account_number / payout_notes widened to text — they hold vault
 *    ciphertext after the identity backfill (AD-02; SQLite affinity makes
 *    this a no-op there, PostgreSQL needs the ALTER).
 *  - The legacy id_type/id_number/id_expiry_date columns are retained until
 *    the backfill moves their values into the registry; finalize_profiles
 *    drops them.
 *
 * Engine strategy: SQLite cannot ALTER an FK or drop a unique constraint —
 * the rebuild uses the copy-swap pattern through RebuildSchema, with a
 * down() that mirrors it back to the pre-R1 shape. PostgreSQL takes plain
 * ALTERs.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (RebuildSchema::isSqlite()) {
            RebuildSchema::copySwap('owner_profiles', function (Blueprint $table): void {
                $table->id();
                // Attribution is backfilled from the user's Owner-role team
                // assignments (next migration); NULL until then.
                $table->foreignId('workspace_id')->nullable();
                $table->foreign('workspace_id', 'owner_profiles_workspace_id_foreign')->references('id')->on('workspaces')->cascadeOnDelete();
                $table->foreignId('user_id');
                $table->foreign('user_id', 'owner_profiles_user_id_foreign')->references('id')->on('users')->restrictOnDelete();
                // Registering / home branch — composite workspace-safe FK;
                // required at verification by the later property rules.
                $table->unsignedBigInteger('branch_id')->nullable();
                $table->unsignedBigInteger('identity_registry_id')->nullable();

                // pending | active | suspended
                $table->string('status', 15)->default('pending');

                // Contact information (unchanged from Phase 2).
                $table->string('phone', 30)->nullable();
                $table->string('alt_phone', 30)->nullable();
                $table->string('address')->nullable();
                $table->string('island', 120)->nullable();

                // Legacy identification columns — moved into the registry by
                // backfill_identity_registry, dropped by finalize_profiles.
                $table->string('id_type', 20)->default('national_id');
                $table->string('id_number', 60)->nullable();
                $table->date('id_expiry_date')->nullable();

                // Verification evidence (BR-14 gate for property submission).
                $table->timestamp('phone_verified_at')->nullable();
                $table->foreignId('verified_by_user_id')->nullable();
                $table->foreign('verified_by_user_id', 'owner_profiles_verified_by_user_id_foreign')->references('id')->on('users')->nullOnDelete();
                $table->timestamp('verified_at')->nullable();

                // Payout details — the number + free-text notes hold vault
                // ciphertext after the backfill, hence text columns.
                $table->string('payout_method', 20)->default('bank_transfer'); // bank_transfer | cash
                $table->string('bank_name', 120)->nullable();
                $table->string('bank_account_holder', 120)->nullable();
                $table->text('bank_account_number')->nullable();
                $table->text('payout_notes')->nullable();

                $table->timestamps();
                $table->softDeletes();

                // One owner profile per user per workspace (AD-03).
                $table->unique(['workspace_id', 'user_id'], 'owner_profiles_workspace_id_user_id_unique');
                // Workspace-safety anchor for later phases' composite FKs.
                $table->unique(['workspace_id', 'id'], 'owner_profiles_workspace_id_id_anchor');
                // Max one owner profile per identity (AD-05).
                $table->unique('identity_registry_id', 'owner_profiles_identity_registry_id_unique');

                // Workspace-safe composite FKs — the same pattern proven by
                // branch_service_areas in Phase 01.
                $table->foreign(['workspace_id', 'branch_id'], 'owner_profiles_workspace_branch_fk')
                    ->references(['workspace_id', 'id'])->on('branches')->restrictOnDelete();
                $table->foreign(['workspace_id', 'identity_registry_id'], 'owner_profiles_workspace_registry_fk')
                    ->references(['workspace_id', 'id'])->on('identity_registry')->restrictOnDelete();

                $table->index(['workspace_id', 'status'], 'owner_profiles_workspace_id_status_index');
                $table->index(['workspace_id', 'branch_id'], 'owner_profiles_workspace_id_branch_id_index');
                $table->index('island', 'owner_profiles_island_index');
            }, [
                'id', 'user_id', 'phone', 'alt_phone', 'address', 'island',
                'id_type', 'id_number', 'id_expiry_date', 'payout_method',
                'bank_name', 'bank_account_holder', 'bank_account_number',
                'payout_notes', 'created_at', 'updated_at',
            ]);

            return;
        }

        // PostgreSQL: plain ALTERs.
        Schema::table('owner_profiles', function (Blueprint $table): void {
            $table->foreignId('workspace_id')->nullable();
            $table->foreign('workspace_id', 'owner_profiles_workspace_id_foreign')->references('id')->on('workspaces')->cascadeOnDelete();
            $table->string('status', 15)->default('pending');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('identity_registry_id')->nullable();
            $table->timestamp('phone_verified_at')->nullable();
            $table->foreignId('verified_by_user_id')->nullable();
            $table->foreign('verified_by_user_id', 'owner_profiles_verified_by_user_id_foreign')->references('id')->on('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->softDeletes();
        });

        // Ciphertext columns (varchar 60/500 → text; metadata-only change).
        DB::statement('ALTER TABLE "owner_profiles" ALTER COLUMN "bank_account_number" TYPE text');
        DB::statement('ALTER TABLE "owner_profiles" ALTER COLUMN "payout_notes" TYPE text');

        // user FK: CASCADE → RESTRICT (drop the default-named constraint).
        RebuildSchema::dropPgConstraint('owner_profiles', 'owner_profiles_user_id_foreign');
        Schema::table('owner_profiles', function (Blueprint $table): void {
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
        });

        // Legacy global uniques → workspace-scoped ones + anchor + registry.
        RebuildSchema::dropPgConstraint('owner_profiles', 'owner_profiles_user_id_unique');
        RebuildSchema::dropPgConstraint('owner_profiles', 'owner_profiles_id_number_unique');
        Schema::table('owner_profiles', function (Blueprint $table): void {
            $table->unique(['workspace_id', 'user_id'], 'owner_profiles_workspace_id_user_id_unique');
            $table->unique(['workspace_id', 'id'], 'owner_profiles_workspace_id_id_anchor');
            $table->unique('identity_registry_id', 'owner_profiles_identity_registry_id_unique');

            $table->foreign(['workspace_id', 'branch_id'], 'owner_profiles_workspace_branch_fk')
                ->references(['workspace_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['workspace_id', 'identity_registry_id'], 'owner_profiles_workspace_registry_fk')
                ->references(['workspace_id', 'id'])->on('identity_registry')->restrictOnDelete();

            $table->index(['workspace_id', 'status'], 'owner_profiles_workspace_id_status_index');
            $table->index(['workspace_id', 'branch_id'], 'owner_profiles_workspace_id_branch_id_index');
        });
    }

    public function down(): void
    {
        if (RebuildSchema::isSqlite()) {
            // Pre-R1 shape (the original Phase 2 table). Best-effort: the
            // restored global id_number unique can fail when the same
            // document was registered in several workspaces — clear the
            // duplicates first (they live in the registry, so nothing is
            // lost).
            RebuildSchema::copySwap('owner_profiles', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id');
                $table->unique('user_id', 'owner_profiles_user_id_unique');
                $table->foreign('user_id', 'owner_profiles_user_id_foreign')->references('id')->on('users')->cascadeOnDelete();
                $table->string('phone', 30)->nullable();
                $table->string('alt_phone', 30)->nullable();
                $table->string('address')->nullable();
                $table->string('island', 120)->nullable();
                $table->string('id_type', 20)->default('national_id');
                $table->string('id_number', 60)->nullable();
                $table->date('id_expiry_date')->nullable();
                $table->string('payout_method', 20)->default('bank_transfer');
                $table->string('bank_name', 120)->nullable();
                $table->string('bank_account_holder', 120)->nullable();
                $table->text('bank_account_number')->nullable();
                $table->text('payout_notes')->nullable();
                $table->timestamps();
                $table->index('island', 'owner_profiles_island_index');
            }, [
                'id', 'user_id', 'phone', 'alt_phone', 'address', 'island',
                'id_type', 'id_number', 'id_expiry_date', 'payout_method',
                'bank_name', 'bank_account_holder', 'bank_account_number',
                'payout_notes', 'created_at', 'updated_at',
            ]);

            return;
        }

        // PostgreSQL: drop the added constraints/columns, restore the
        // original FK + uniques.
        RebuildSchema::dropPgConstraint('owner_profiles', 'owner_profiles_workspace_registry_fk');
        RebuildSchema::dropPgConstraint('owner_profiles', 'owner_profiles_workspace_branch_fk');
        RebuildSchema::dropPgConstraint('owner_profiles', 'owner_profiles_identity_registry_id_unique');
        RebuildSchema::dropPgConstraint('owner_profiles', 'owner_profiles_workspace_id_id_anchor');
        RebuildSchema::dropPgConstraint('owner_profiles', 'owner_profiles_workspace_id_user_id_unique');

        Schema::table('owner_profiles', function (Blueprint $table): void {
            $table->dropIndex(['workspace_id', 'status']);
            $table->dropIndex(['workspace_id', 'branch_id']);
            $table->dropForeign(['workspace_id']);
            $table->dropForeign(['verified_by_user_id']);
            $table->dropColumn([
                'workspace_id', 'status', 'branch_id', 'identity_registry_id',
                'phone_verified_at', 'verified_by_user_id', 'verified_at', 'deleted_at',
            ]);
            // Original Phase 2 constraints: one profile per user (global) and
            // the CASCADE user FK.
            // Same replay-collision guard as the client side: drop the
            // RESTRICT FK that finalize_profiles' down() restored before
            // re-adding the kit CASCADE shape.
            RebuildSchema::dropPgConstraint('owner_profiles', 'owner_profiles_user_id_foreign');
            $table->unique('user_id', 'owner_profiles_user_id_unique');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }
};
