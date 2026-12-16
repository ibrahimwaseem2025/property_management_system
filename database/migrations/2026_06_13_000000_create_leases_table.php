<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * leases — the legally relevant agreement (FINAL-INTEGRATED-SCHEMA §2.7.1).
 * The row snapshots the principal parties and terms at signing; history is
 * never rewritten (BR-59). Vocabulary mapping (§11): the blueprint's
 * `pending_approval` state is carried by the draft row's approved_by/at
 * columns (BR-52) — approval is a column stamp, `awaiting_signatures` the
 * first moved status.
 *
 * BR-54: at most ONE LIVE lease per unit — the PARTIAL unique index over
 * the live statuses (identical statement text on SQLite and PostgreSQL;
 * dual-engine pattern). Draft and terminal leases never conflict.
 *
 * The financial columns (advance/deposit amounts) are the SNAPSHOT the R7
 * ledger consumes: the `security_deposits` row and the advance/first rent
 * schedules are created by R7's financial services on the activation
 * transaction (documented R6 seam — deviation R6-D1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->string('lease_reference', 60);
            $table->unsignedBigInteger('application_id')->nullable();
            $table->unsignedBigInteger('property_id');
            $table->unsignedBigInteger('property_unit_id');
            $table->unsignedBigInteger('owner_profile_id');
            $table->unsignedBigInteger('client_profile_id');
            $table->unsignedBigInteger('branch_id');
            $table->foreignId('executing_staff_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('renewed_from_lease_id')->nullable();
            $table->date('start_date');
            $table->date('end_date');
            $table->unsignedSmallInteger('duration_months');
            $table->decimal('monthly_rent', 12, 2);
            $table->decimal('advance_amount', 12, 2)->default(0);
            $table->decimal('security_deposit_amount', 12, 2)->default(0);
            $table->char('currency_code', 3)->default('MVR');
            $table->string('payment_frequency', 20)->default('monthly');
            $table->string('status', 30)->default('draft');
            $table->string('council_registration_ref', 60)->nullable();
            $table->date('council_registered_on')->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->timestamp('fully_signed_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('terminated_at')->nullable();
            $table->text('termination_reason')->nullable();
            $table->timestamp('renewal_reminder_sent_at')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'id']);
            $table->unique(['workspace_id', 'lease_reference']);
            $table->foreign(['workspace_id', 'application_id'], 'leases_workspace_application_fk')
                ->references(['workspace_id', 'id'])->on('rental_applications')->nullOnDelete();
            $table->foreign(['workspace_id', 'property_id'], 'leases_workspace_property_fk')
                ->references(['workspace_id', 'id'])->on('properties')->restrictOnDelete();
            $table->foreign(['workspace_id', 'property_unit_id'], 'leases_workspace_unit_fk')
                ->references(['workspace_id', 'id'])->on('property_units')->restrictOnDelete();
            $table->foreign(['workspace_id', 'owner_profile_id'], 'leases_workspace_owner_fk')
                ->references(['workspace_id', 'id'])->on('owner_profiles')->restrictOnDelete();
            $table->foreign(['workspace_id', 'client_profile_id'], 'leases_workspace_client_fk')
                ->references(['workspace_id', 'id'])->on('client_profiles')->restrictOnDelete();
            $table->foreign(['workspace_id', 'branch_id'], 'leases_workspace_branch_fk')
                ->references(['workspace_id', 'id'])->on('branches')->restrictOnDelete();
            // Self-reference successor chain (BR-59): composite onto the
            // anchor — a renewal can never cross workspaces.
            $table->foreign(['workspace_id', 'renewed_from_lease_id'], 'leases_workspace_renewal_fk')
                ->references(['workspace_id', 'id'])->on('leases')->nullOnDelete();

            $table->index(['workspace_id', 'status']);
            $table->index(['workspace_id', 'property_unit_id', 'start_date', 'end_date']);
            $table->index(['workspace_id', 'client_profile_id']);
            $table->index(['workspace_id', 'owner_profile_id']);
        });

        // Structural rules (end_date > start_date; duration ≥ 1) — "CHECK
        // where supported": PostgreSQL gets native CHECK constraints;
        // SQLite (the test engine) cannot ALTER TABLE ADD CONSTRAINT, so
        // the same rules install as BEFORE INSERT/UPDATE triggers that
        // RAISE(ABORT) — the R2 ownerships precedent, violations throw
        // QueryException on BOTH engines.
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE leases ADD CONSTRAINT leases_end_after_start_check CHECK (end_date > start_date)');
            DB::statement('ALTER TABLE leases ADD CONSTRAINT leases_duration_positive_check CHECK (duration_months >= 1)');
        } else {
            DB::statement(<<<'SQL'
                CREATE TRIGGER leases_dates_insert_check
                BEFORE INSERT ON "leases"
                FOR EACH ROW WHEN NEW."end_date" <= NEW."start_date"
                BEGIN SELECT RAISE(ABORT, 'end_date must be after start_date'); END
            SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER leases_dates_update_check
                BEFORE UPDATE ON "leases"
                FOR EACH ROW WHEN NEW."end_date" <= NEW."start_date"
                BEGIN SELECT RAISE(ABORT, 'end_date must be after start_date'); END
            SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER leases_duration_insert_check
                BEFORE INSERT ON "leases"
                FOR EACH ROW WHEN NEW."duration_months" < 1
                BEGIN SELECT RAISE(ABORT, 'duration_months must be >= 1'); END
            SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER leases_duration_update_check
                BEFORE UPDATE ON "leases"
                FOR EACH ROW WHEN NEW."duration_months" < 1
                BEGIN SELECT RAISE(ABORT, 'duration_months must be >= 1'); END
            SQL);
        }

        // BR-54 — one LIVE lease per unit. Identical statement text on both
        // engines; the friendly service check rides on top.
        DB::statement(
            'CREATE UNIQUE INDEX "leases_one_live_per_unit" '
            .'ON "leases" ("property_unit_id") '
            ."WHERE \"status\" IN ('awaiting_signatures','partially_signed','active')",
        );
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE leases DROP CONSTRAINT IF EXISTS leases_end_after_start_check');
            DB::statement('ALTER TABLE leases DROP CONSTRAINT IF EXISTS leases_duration_positive_check');
        } else {
            DB::statement('DROP TRIGGER IF EXISTS leases_dates_insert_check');
            DB::statement('DROP TRIGGER IF EXISTS leases_dates_update_check');
            DB::statement('DROP TRIGGER IF EXISTS leases_duration_insert_check');
            DB::statement('DROP TRIGGER IF EXISTS leases_duration_update_check');
        }

        Schema::dropIfExists('leases');
    }
};
