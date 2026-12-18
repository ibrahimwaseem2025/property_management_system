<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * deposit_transactions — the immutable movement ledger behind the deposit
 * liability (BR-74 + §17.5.6 discipline): deposits grow what we hold,
 * deductions shrink it with a MANDATORY reason and actor, refunds only
 * leave with Branch Manager approval (the approval gate lives in
 * DepositService/SecurityDepositPolicy — the row is the evidence).
 *
 * Rows are append-only: created_at only, no updated_at. The balance rule
 * (never negative) is a service-side transactional check; the DB carries
 * the deduction-reason and positivity CHECKs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deposit_transactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('security_deposit_id');
            $table->string('type', 15);
            $table->decimal('amount', 12, 2);
            $table->string('reason', 255)->nullable();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            // Cross-ledger link: a refund transaction carries the receipt
            // number of its cash-side refund payment.
            $table->string('reference', 80)->nullable();
            $table->timestamp('occurred_at');
            $table->timestamp('created_at')->nullable();

            $table->unique(['workspace_id', 'id']);
            $table->foreign(['workspace_id', 'security_deposit_id'], 'deposit_transactions_workspace_deposit_fk')
                ->references(['workspace_id', 'id'])->on('security_deposits')->cascadeOnDelete();

            $table->index(['security_deposit_id', 'occurred_at']);
            $table->index(['workspace_id', 'type']);
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE deposit_transactions ADD CONSTRAINT deposit_transactions_amount_positive_check CHECK (amount > 0)');
            DB::statement("ALTER TABLE deposit_transactions ADD CONSTRAINT deposit_transactions_deduction_reason_check CHECK (type <> 'deduction' OR reason IS NOT NULL)");
        } else {
            DB::statement(<<<'SQL'
                CREATE TRIGGER deposit_transactions_amount_insert_check
                BEFORE INSERT ON "deposit_transactions"
                FOR EACH ROW WHEN NEW."amount" <= 0
                BEGIN SELECT RAISE(ABORT, 'amount must be > 0'); END
            SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER deposit_transactions_deduction_reason_insert_check
                BEFORE INSERT ON "deposit_transactions"
                FOR EACH ROW WHEN NEW."type" = 'deduction' AND (NEW."reason" IS NULL OR TRIM(NEW."reason") = '')
                BEGIN SELECT RAISE(ABORT, 'a deduction requires a reason'); END
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE deposit_transactions DROP CONSTRAINT IF EXISTS deposit_transactions_amount_positive_check');
            DB::statement('ALTER TABLE deposit_transactions DROP CONSTRAINT IF EXISTS deposit_transactions_deduction_reason_check');
        } else {
            DB::statement('DROP TRIGGER IF EXISTS deposit_transactions_amount_insert_check');
            DB::statement('DROP TRIGGER IF EXISTS deposit_transactions_deduction_reason_insert_check');
        }

        Schema::dropIfExists('deposit_transactions');
    }
};
