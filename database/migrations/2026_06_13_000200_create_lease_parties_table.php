<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * lease_parties — the additional contractual parties beside the principal
 * pair that lives on the lease row (§2.7.3): co-tenants, guarantors,
 * co-owners. EXACTLY ONE of the two profile FKs is set — the app rule +
 * the CHECK constraint (identical on both engines).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lease_parties', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('lease_id');
            $table->unsignedBigInteger('owner_profile_id')->nullable();
            $table->unsignedBigInteger('client_profile_id')->nullable();
            $table->string('party_role', 30);
            $table->timestamps();

            $table->foreign(['workspace_id', 'lease_id'], 'lease_parties_workspace_lease_fk')
                ->references(['workspace_id', 'id'])->on('leases')->restrictOnDelete();
            $table->foreign(['workspace_id', 'owner_profile_id'], 'lease_parties_workspace_owner_fk')
                ->references(['workspace_id', 'id'])->on('owner_profiles')->restrictOnDelete();
            $table->foreign(['workspace_id', 'client_profile_id'], 'lease_parties_workspace_client_fk')
                ->references(['workspace_id', 'id'])->on('client_profiles')->restrictOnDelete();

            $table->index(['workspace_id', 'lease_id']);
        });

        // Exactly one of the two profile FKs (XOR on NULL-ness). PostgreSQL
        // gets the native CHECK; SQLite installs the equivalent triggers
        // (the R2 ownerships pattern — violations throw on both engines).
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE lease_parties ADD CONSTRAINT lease_parties_exactly_one_profile_check CHECK (((owner_profile_id IS NULL) <> (client_profile_id IS NULL)))');
        } else {
            DB::statement(<<<'SQL'
                CREATE TRIGGER lease_parties_profile_insert_check
                BEFORE INSERT ON "lease_parties"
                FOR EACH ROW WHEN (NEW."owner_profile_id" IS NULL) = (NEW."client_profile_id" IS NULL)
                BEGIN SELECT RAISE(ABORT, 'a lease party links exactly one profile'); END
            SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER lease_parties_profile_update_check
                BEFORE UPDATE ON "lease_parties"
                FOR EACH ROW WHEN (NEW."owner_profile_id" IS NULL) = (NEW."client_profile_id" IS NULL)
                BEGIN SELECT RAISE(ABORT, 'a lease party links exactly one profile'); END
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE lease_parties DROP CONSTRAINT IF EXISTS lease_parties_exactly_one_profile_check');
        } else {
            DB::statement('DROP TRIGGER IF EXISTS lease_parties_profile_insert_check');
            DB::statement('DROP TRIGGER IF EXISTS lease_parties_profile_update_check');
        }

        Schema::dropIfExists('lease_parties');
    }
};
