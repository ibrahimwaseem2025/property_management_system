<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * payment_allocations — the join between the cash ledger and the
 * receivables: which slice of which receipt settles which schedule row.
 * A pure child of its payment (cascade), but RESTRICT to the schedule —
 * an allocation is evidence money moved (FINAL-INTEGRATED-SCHEMA §2
 * referential policy).
 *
 * Reversal is SOFT (status=reversed + the actor and the moment) — the row
 * survives as the audit trail; nothing here is ever hard-deleted by the
 * application. Both caps (Σ ≤ payment remainder, Σ per schedule ≤
 * schedule amount) live in AllocationService's locked transaction; the
 * DB enforces positivity only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('payment_id');
            // Nullable by design: deposit- and fee-side allocations (a
            // later workstream's ledger) reuse this table without a
            // schedule; R7's AllocationService always targets a schedule.
            $table->unsignedBigInteger('rent_schedule_id')->nullable();
            $table->decimal('amount', 12, 2);
            $table->string('status', 15)->default('active');
            $table->timestamp('reversed_at')->nullable();
            $table->unsignedBigInteger('reversed_by_user_id')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'id']);
            $table->foreign(['workspace_id', 'payment_id'], 'payment_allocations_workspace_payment_fk')
                ->references(['workspace_id', 'id'])->on('payments')->cascadeOnDelete();
            $table->foreign(['workspace_id', 'rent_schedule_id'], 'payment_allocations_workspace_schedule_fk')
                ->references(['workspace_id', 'id'])->on('rent_schedules')->restrictOnDelete();
            $table->foreign('reversed_by_user_id')->references('id')->on('users')->nullOnDelete();

            $table->index(['payment_id', 'status']);
            $table->index(['rent_schedule_id', 'status']);
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE payment_allocations ADD CONSTRAINT payment_allocations_amount_positive_check CHECK (amount > 0)');
        } else {
            DB::statement(<<<'SQL'
                CREATE TRIGGER payment_allocations_amount_insert_check
                BEFORE INSERT ON "payment_allocations"
                FOR EACH ROW WHEN NEW."amount" <= 0
                BEGIN SELECT RAISE(ABORT, 'amount must be > 0'); END
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE payment_allocations DROP CONSTRAINT IF EXISTS payment_allocations_amount_positive_check');
        } else {
            DB::statement('DROP TRIGGER IF EXISTS payment_allocations_amount_insert_check');
        }

        Schema::dropIfExists('payment_allocations');
    }
};
