<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * owner_payout_items — the statement's line items: which receipt or fee
 * row contributed what to the payout (rent / fee / adjustment). Items are
 * the calculation's artefacts — a RECALC of a calculated-only payout
 * replaces them wholesale, but an approved/paid payout's items are locked
 * history; hence RESTRICT to payment and fee rows (never lose what a
 * statement was built from).
 *
 * The anonymisation discipline (ADR-011, BR-77) lives one layer up: the
 * owner-facing payload whitelists fields — these rows themselves only
 * ever carry receipt references, never tenant names.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_payout_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('owner_payout_id');
            $table->unsignedBigInteger('lease_id');
            $table->unsignedBigInteger('payment_id')->nullable();
            $table->unsignedBigInteger('management_fee_id')->nullable();
            $table->string('item_type', 15);
            $table->decimal('amount', 12, 2);
            $table->string('description', 160)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['workspace_id', 'id']);
            $table->foreign(['workspace_id', 'owner_payout_id'], 'owner_payout_items_workspace_payout_fk')
                ->references(['workspace_id', 'id'])->on('owner_payouts')->cascadeOnDelete();
            $table->foreign(['workspace_id', 'lease_id'], 'owner_payout_items_workspace_lease_fk')
                ->references(['workspace_id', 'id'])->on('leases')->restrictOnDelete();
            $table->foreign(['workspace_id', 'payment_id'], 'owner_payout_items_workspace_payment_fk')
                ->references(['workspace_id', 'id'])->on('payments')->restrictOnDelete();
            $table->foreign(['workspace_id', 'management_fee_id'], 'owner_payout_items_workspace_fee_fk')
                ->references(['workspace_id', 'id'])->on('management_fees')->restrictOnDelete();

            $table->index(['owner_payout_id', 'item_type']);
            $table->index(['workspace_id', 'lease_id']);
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE owner_payout_items ADD CONSTRAINT owner_payout_items_amount_non_negative_check CHECK (amount >= 0)');
        } else {
            DB::statement(<<<'SQL'
                CREATE TRIGGER owner_payout_items_amount_insert_check
                BEFORE INSERT ON "owner_payout_items"
                FOR EACH ROW WHEN NEW."amount" < 0
                BEGIN SELECT RAISE(ABORT, 'amount must be >= 0'); END
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE owner_payout_items DROP CONSTRAINT IF EXISTS owner_payout_items_amount_non_negative_check');
        } else {
            DB::statement('DROP TRIGGER IF EXISTS owner_payout_items_amount_insert_check');
        }

        Schema::dropIfExists('owner_payout_items');
    }
};
