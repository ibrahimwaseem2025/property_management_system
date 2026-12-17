<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * payments — the append-only cash ledger (ADR-009 option B, BR-71,
 * NFR-D01: rows are never updated or deleted; corrections are reversal
 * rows linked via parent_payment_id). Amounts are ALWAYS positive — the
 * `type` (payment/reversal/refund) carries the direction, matching
 * data-dictionary §7.2.
 *
 * Receipt numbers come from the R2 workspace-sequence allocator
 * (SequenceType::Payment) — UNIQUE (workspace_id, receipt_number). The
 * external reference de-duplicates per method: a PARTIAL unique index on
 * (workspace_id, method, external_reference) where the reference is not
 * null (bank slips and transfer ids are the de-dup key; cash has none).
 *
 * The table has NO updated_at: an append-only ledger has no "last edited"
 * moment (the model additionally throws on update/delete).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('lease_id');
            $table->unsignedBigInteger('client_profile_id');
            $table->string('receipt_number', 30);
            $table->string('type', 15)->default('payment');
            $table->decimal('amount', 12, 2);
            $table->string('method', 20);
            $table->string('external_reference', 80)->nullable();
            $table->date('paid_at');
            $table->unsignedBigInteger('parent_payment_id')->nullable();
            $table->foreignId('recorded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('proof_file_item_id')->nullable();
            $table->string('notes', 255)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['workspace_id', 'id']);
            $table->unique(['workspace_id', 'receipt_number']);
            $table->foreign(['workspace_id', 'lease_id'], 'payments_workspace_lease_fk')
                ->references(['workspace_id', 'id'])->on('leases')->restrictOnDelete();
            $table->foreign(['workspace_id', 'branch_id'], 'payments_workspace_branch_fk')
                ->references(['workspace_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['workspace_id', 'client_profile_id'], 'payments_workspace_client_fk')
                ->references(['workspace_id', 'id'])->on('client_profiles')->restrictOnDelete();
            // Self-reference: a reversal/refund points at the row it
            // corrects — same workspace by construction.
            $table->foreign(['workspace_id', 'parent_payment_id'], 'payments_workspace_parent_fk')
                ->references(['workspace_id', 'id'])->on('payments')->restrictOnDelete();
            $table->foreign('proof_file_item_id')->references('id')->on('file_items')->nullOnDelete();

            $table->index(['workspace_id', 'lease_id', 'paid_at']);
            $table->index(['workspace_id', 'client_profile_id']);
            $table->index(['workspace_id', 'branch_id', 'paid_at']);
            $table->index(['paid_at', 'type']);
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_amount_positive_check CHECK (amount > 0)');
        } else {
            DB::statement(<<<'SQL'
                CREATE TRIGGER payments_amount_insert_check
                BEFORE INSERT ON "payments"
                FOR EACH ROW WHEN NEW."amount" <= 0
                BEGIN SELECT RAISE(ABORT, 'amount must be > 0'); END
            SQL);
        }

        // External-reference de-dup: one receipt per (workspace, method,
        // reference) — only when a reference exists at all.
        DB::statement(
            'CREATE UNIQUE INDEX "payments_external_reference_dedup" '
            .'ON "payments" ("workspace_id", "method", "external_reference") '
            .'WHERE "external_reference" IS NOT NULL',
        );
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE payments DROP CONSTRAINT IF EXISTS payments_amount_positive_check');
        } else {
            DB::statement('DROP TRIGGER IF EXISTS payments_amount_insert_check');
        }

        Schema::dropIfExists('payments');
    }
};
