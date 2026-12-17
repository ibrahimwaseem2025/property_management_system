<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * owner_payouts — the monthly owner settlement (BR-75: monthly, per
 * lease; BR-77: owners see only their own; AR-13: statement download via
 * file_items — statement_file_item_id, SET NULL when the file goes).
 *
 * Header arithmetic (gross − fees = net) is asserted against Σ items by
 * PayoutCalculator inside the writing transaction. One LIVE payout per
 * (lease, period_month): a PARTIAL unique index (status <> void) keeps
 * the mandated re-calc path (void a calculated-only payout, recreate)
 * open while approved/paid rows lock their period.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_payouts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('owner_profile_id');
            $table->unsignedBigInteger('lease_id');
            $table->date('period_month');
            $table->decimal('gross_rent', 12, 2)->default(0);
            $table->decimal('fees_total', 12, 2)->default(0);
            $table->decimal('net_amount', 12, 2)->default(0);
            $table->string('status', 15)->default('calculated');
            $table->string('payout_reference', 60)->nullable();
            $table->foreignId('calculated_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->date('paid_at')->nullable();
            $table->unsignedBigInteger('statement_file_item_id')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'id']);
            $table->foreign(['workspace_id', 'branch_id'], 'owner_payouts_workspace_branch_fk')
                ->references(['workspace_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['workspace_id', 'owner_profile_id'], 'owner_payouts_workspace_owner_fk')
                ->references(['workspace_id', 'id'])->on('owner_profiles')->restrictOnDelete();
            $table->foreign(['workspace_id', 'lease_id'], 'owner_payouts_workspace_lease_fk')
                ->references(['workspace_id', 'id'])->on('leases')->restrictOnDelete();
            $table->foreign('statement_file_item_id')->references('id')->on('file_items')->nullOnDelete();

            $table->index(['workspace_id', 'owner_profile_id', 'period_month']);
            $table->index(['workspace_id', 'branch_id', 'status']);
            $table->index(['period_month', 'status']);
        });

        // One LIVE payout per (lease, period).
        DB::statement(
            'CREATE UNIQUE INDEX "owner_payouts_one_live_per_period" '
            .'ON "owner_payouts" ("lease_id", "period_month") '
            ."WHERE \"status\" <> 'void'",
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_payouts');
    }
};
