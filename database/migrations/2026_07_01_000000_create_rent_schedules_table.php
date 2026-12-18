<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * rent_schedules — the receivable rows the lease generates (BR-70: the
 * advance and one monthly rent per month of the term). The writing paths
 * are R7's ScheduleGenerator alone (activation seam + rolling scheduler);
 * settlement state is DERIVED from allocations (BR-73 — partial when
 * under-covered, settled when covered; "overdue" stays computed, never
 * stored).
 *
 * One LIVE schedule per (lease, period_month): the PARTIAL unique index
 * (status <> void — identical statement text on SQLite and PostgreSQL,
 * the R6 BR-54 dual-engine pattern) refuses duplicates at the DB level
 * while keeping the mandated void+recreate correction path open. A voided
 * row is immutable history; the replacement row is a new insert.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rent_schedules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('lease_id');
            // The month the charge belongs to — always the first of the
            // month, so grouping/payout arithmetic never depends on the
            // due day.
            $table->date('period_month');
            // BR-70 lists the advance and the monthly rents as SEPARATE
            // charge kinds — both can fall in the start month, so the live
            // uniqueness key carries the kind (the approved design doc's
            // lease_charges key precedent: UNIQUE(lease_id, type,
            // period_start)).
            $table->string('charge_kind', 20)->default('monthly_rent');
            $table->date('due_date');
            $table->decimal('amount', 12, 2);
            $table->string('status', 15)->default('pending');
            $table->string('generated_from', 15)->default('activation');
            $table->timestamp('settled_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason', 255)->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'id']);
            $table->foreign(['workspace_id', 'lease_id'], 'rent_schedules_workspace_lease_fk')
                ->references(['workspace_id', 'id'])->on('leases')->restrictOnDelete();

            $table->index(['workspace_id', 'lease_id', 'status']);
            $table->index(['due_date', 'status']);
        });

        // amount > 0 — CHECK where supported (pg constraint; SQLite
        // BEFORE triggers per the R2/R6 dual-engine precedent).
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE rent_schedules ADD CONSTRAINT rent_schedules_amount_positive_check CHECK (amount > 0)');
        } else {
            DB::statement(<<<'SQL'
                CREATE TRIGGER rent_schedules_amount_insert_check
                BEFORE INSERT ON "rent_schedules"
                FOR EACH ROW WHEN NEW."amount" <= 0
                BEGIN SELECT RAISE(ABORT, 'amount must be > 0'); END
            SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER rent_schedules_amount_update_check
                BEFORE UPDATE ON "rent_schedules"
                FOR EACH ROW WHEN NEW."amount" <= 0
                BEGIN SELECT RAISE(ABORT, 'amount must be > 0'); END
            SQL);
        }

        // One LIVE schedule per (lease, period, charge kind) — the advance
        // and the first monthly rent coexist in the start month (BR-70).
        DB::statement(
            'CREATE UNIQUE INDEX "rent_schedules_one_live_per_period" '
            .'ON "rent_schedules" ("lease_id", "period_month", "charge_kind") '
            ."WHERE \"status\" <> 'void'",
        );
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE rent_schedules DROP CONSTRAINT IF EXISTS rent_schedules_amount_positive_check');
        } else {
            DB::statement('DROP TRIGGER IF EXISTS rent_schedules_amount_insert_check');
            DB::statement('DROP TRIGGER IF EXISTS rent_schedules_amount_update_check');
        }

        Schema::dropIfExists('rent_schedules');
    }
};
