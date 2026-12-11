<?php

declare(strict_types=1);

use App\Domains\Profiles\Services\ProfileBackfillValidator;
use App\Domains\Profiles\Services\RebuildSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Finalize profiles (precursor M8) — the destructive step, gated by
 * validations V1–V6. Runs ONLY after the workspace + identity backfills
 * produced a verified-consistent dataset:
 *
 *  V1  no profile row without a workspace (quarantined rows must be
 *      resolved first — the migration fails loudly rather than dropping)
 *  V2  every registry row's ciphertext decrypts
 *  V3  every stored id_hash equals the recomputed HMAC
 *  V4  no duplicate (workspace_id, document_type, id_hash) in the registry
 *  V5  every profile→registry link is same-workspace
 *  V6  every bank_account_number / payout_notes value is vault ciphertext
 *
 * Then: enforce workspace_id NOT NULL and drop the legacy owner identity
 * columns (id_type / id_number / id_expiry_date) — their values live in the
 * identity registry now. SQLite re-rebuilds both tables to the final shape;
 * PostgreSQL ALTERs in place.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(ProfileBackfillValidator::class)->validate();

        if (RebuildSchema::isSqlite()) {
            // Final owner shape: intermediate shape minus the legacy
            // identity columns, workspace_id NOT NULL.
            RebuildSchema::copySwap('owner_profiles', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('workspace_id');
                $table->foreign('workspace_id', 'owner_profiles_workspace_id_foreign')->references('id')->on('workspaces')->cascadeOnDelete();
                $table->foreignId('user_id');
                $table->foreign('user_id', 'owner_profiles_user_id_foreign')->references('id')->on('users')->restrictOnDelete();
                $table->unsignedBigInteger('branch_id')->nullable();
                $table->unsignedBigInteger('identity_registry_id')->nullable();
                $table->string('status', 15)->default('pending');
                $table->string('phone', 30)->nullable();
                $table->string('alt_phone', 30)->nullable();
                $table->string('address')->nullable();
                $table->string('island', 120)->nullable();
                $table->timestamp('phone_verified_at')->nullable();
                $table->foreignId('verified_by_user_id')->nullable();
                $table->foreign('verified_by_user_id', 'owner_profiles_verified_by_user_id_foreign')->references('id')->on('users')->nullOnDelete();
                $table->timestamp('verified_at')->nullable();
                $table->string('payout_method', 20)->default('bank_transfer');
                $table->string('bank_name', 120)->nullable();
                $table->string('bank_account_holder', 120)->nullable();
                $table->text('bank_account_number')->nullable();
                $table->text('payout_notes')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->unique(['workspace_id', 'user_id'], 'owner_profiles_workspace_id_user_id_unique');
                $table->unique(['workspace_id', 'id'], 'owner_profiles_workspace_id_id_anchor');
                $table->unique('identity_registry_id', 'owner_profiles_identity_registry_id_unique');

                $table->foreign(['workspace_id', 'branch_id'], 'owner_profiles_workspace_branch_fk')
                    ->references(['workspace_id', 'id'])->on('branches')->restrictOnDelete();
                $table->foreign(['workspace_id', 'identity_registry_id'], 'owner_profiles_workspace_registry_fk')
                    ->references(['workspace_id', 'id'])->on('identity_registry')->restrictOnDelete();

                $table->index(['workspace_id', 'status'], 'owner_profiles_workspace_id_status_index');
                $table->index(['workspace_id', 'branch_id'], 'owner_profiles_workspace_id_branch_id_index');
                $table->index('island', 'owner_profiles_island_index');
            }, [
                'id', 'workspace_id', 'user_id', 'branch_id', 'identity_registry_id',
                'status', 'phone', 'alt_phone', 'address', 'island',
                'phone_verified_at', 'verified_by_user_id', 'verified_at',
                'payout_method', 'bank_name', 'bank_account_holder',
                'bank_account_number', 'payout_notes', 'created_at', 'updated_at', 'deleted_at',
            ]);

            RebuildSchema::copySwap('client_profiles', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('workspace_id');
                $table->foreign('workspace_id', 'client_profiles_workspace_id_foreign')->references('id')->on('workspaces')->cascadeOnDelete();
                $table->foreignId('user_id');
                $table->foreign('user_id', 'client_profiles_user_id_foreign')->references('id')->on('users')->restrictOnDelete();
                $table->unsignedBigInteger('branch_id')->nullable();
                $table->unsignedBigInteger('identity_registry_id')->nullable();
                $table->foreignId('managed_by_user_id')->nullable();
                $table->foreign('managed_by_user_id', 'client_profiles_managed_by_user_id_foreign')->references('id')->on('users')->nullOnDelete();
                $table->string('status', 15)->default('pending');
                $table->string('phone', 30)->nullable();
                $table->string('alt_phone', 30)->nullable();
                $table->date('date_of_birth')->nullable();
                $table->string('nationality', 80)->nullable();
                $table->foreignId('nationality_country_id')->nullable();
                $table->foreign('nationality_country_id', 'client_profiles_nationality_country_id_foreign')->references('id')->on('countries')->restrictOnDelete();
                $table->unsignedInteger('household_size')->nullable();
                $table->text('preferred_islands')->nullable();
                $table->unsignedSmallInteger('min_bedrooms')->nullable();
                $table->unsignedSmallInteger('max_bedrooms')->nullable();
                $table->string('furnished', 20)->default('any');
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
                'id', 'workspace_id', 'user_id', 'branch_id', 'identity_registry_id',
                'managed_by_user_id', 'status', 'phone', 'alt_phone', 'date_of_birth',
                'nationality', 'nationality_country_id', 'household_size',
                'preferred_islands', 'min_bedrooms', 'max_bedrooms', 'furnished',
                'max_rent_budget', 'currency', 'notes', 'phone_verified_at',
                'verified_by_user_id', 'verified_at', 'created_at', 'updated_at', 'deleted_at',
            ]);

            return;
        }

        // PostgreSQL: in-place finalisation.
        Schema::table('owner_profiles', function (Blueprint $table): void {
            $table->dropColumn(['id_type', 'id_number', 'id_expiry_date']);
        });
        DB::statement('ALTER TABLE "owner_profiles" ALTER COLUMN "workspace_id" SET NOT NULL');

        DB::statement('ALTER TABLE "client_profiles" ALTER COLUMN "workspace_id" SET NOT NULL');
    }

    public function down(): void
    {
        if (RebuildSchema::isSqlite()) {
            // Restore the intermediate shape (legacy columns re-added NULL;
            // workspace back to nullable). Data: id columns come back empty —
            // the values are recoverable from the registry (document_type +
            // decrypt) if fidelity is needed manually.
            RebuildSchema::copySwap('owner_profiles', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('workspace_id')->nullable();
                $table->foreign('workspace_id', 'owner_profiles_workspace_id_foreign')->references('id')->on('workspaces')->cascadeOnDelete();
                $table->foreignId('user_id');
                $table->foreign('user_id', 'owner_profiles_user_id_foreign')->references('id')->on('users')->restrictOnDelete();
                $table->unsignedBigInteger('branch_id')->nullable();
                $table->unsignedBigInteger('identity_registry_id')->nullable();
                $table->string('status', 15)->default('pending');
                $table->string('phone', 30)->nullable();
                $table->string('alt_phone', 30)->nullable();
                $table->string('address')->nullable();
                $table->string('island', 120)->nullable();
                $table->string('id_type', 20)->default('national_id');
                $table->string('id_number', 60)->nullable();
                $table->date('id_expiry_date')->nullable();
                $table->timestamp('phone_verified_at')->nullable();
                $table->foreignId('verified_by_user_id')->nullable();
                $table->foreign('verified_by_user_id', 'owner_profiles_verified_by_user_id_foreign')->references('id')->on('users')->nullOnDelete();
                $table->timestamp('verified_at')->nullable();
                $table->string('payout_method', 20)->default('bank_transfer');
                $table->string('bank_name', 120)->nullable();
                $table->string('bank_account_holder', 120)->nullable();
                $table->text('bank_account_number')->nullable();
                $table->text('payout_notes')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->unique(['workspace_id', 'user_id'], 'owner_profiles_workspace_id_user_id_unique');
                $table->unique(['workspace_id', 'id'], 'owner_profiles_workspace_id_id_anchor');
                $table->unique('identity_registry_id', 'owner_profiles_identity_registry_id_unique');

                $table->foreign(['workspace_id', 'branch_id'], 'owner_profiles_workspace_branch_fk')
                    ->references(['workspace_id', 'id'])->on('branches')->restrictOnDelete();
                $table->foreign(['workspace_id', 'identity_registry_id'], 'owner_profiles_workspace_registry_fk')
                    ->references(['workspace_id', 'id'])->on('identity_registry')->restrictOnDelete();

                $table->index(['workspace_id', 'status'], 'owner_profiles_workspace_id_status_index');
                $table->index(['workspace_id', 'branch_id'], 'owner_profiles_workspace_id_branch_id_index');
                $table->index('island', 'owner_profiles_island_index');
            }, [
                'id', 'workspace_id', 'user_id', 'branch_id', 'identity_registry_id',
                'status', 'phone', 'alt_phone', 'address', 'island',
                'phone_verified_at', 'verified_by_user_id', 'verified_at',
                'payout_method', 'bank_name', 'bank_account_holder',
                'bank_account_number', 'payout_notes', 'created_at', 'updated_at', 'deleted_at',
            ]);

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
                $table->string('status', 15)->default('pending');
                $table->string('phone', 30)->nullable();
                $table->string('alt_phone', 30)->nullable();
                $table->date('date_of_birth')->nullable();
                $table->string('nationality', 80)->nullable();
                $table->foreignId('nationality_country_id')->nullable();
                $table->foreign('nationality_country_id', 'client_profiles_nationality_country_id_foreign')->references('id')->on('countries')->restrictOnDelete();
                $table->unsignedInteger('household_size')->nullable();
                $table->text('preferred_islands')->nullable();
                $table->unsignedSmallInteger('min_bedrooms')->nullable();
                $table->unsignedSmallInteger('max_bedrooms')->nullable();
                $table->string('furnished', 20)->default('any');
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
                'id', 'workspace_id', 'user_id', 'branch_id', 'identity_registry_id',
                'managed_by_user_id', 'status', 'phone', 'alt_phone', 'date_of_birth',
                'nationality', 'nationality_country_id', 'household_size',
                'preferred_islands', 'min_bedrooms', 'max_bedrooms', 'furnished',
                'max_rent_budget', 'currency', 'notes', 'phone_verified_at',
                'verified_by_user_id', 'verified_at', 'created_at', 'updated_at', 'deleted_at',
            ]);

            return;
        }

        // PostgreSQL: re-add the legacy columns (NULL) and relax NOT NULL.
        Schema::table('owner_profiles', function (Blueprint $table): void {
            $table->string('id_type', 20)->default('national_id')->nullable();
            $table->string('id_number', 60)->nullable();
            $table->date('id_expiry_date')->nullable();
        });
        DB::statement('ALTER TABLE "owner_profiles" ALTER COLUMN "workspace_id" DROP NOT NULL');
        DB::statement('ALTER TABLE "client_profiles" ALTER COLUMN "workspace_id" DROP NOT NULL');
    }
};
