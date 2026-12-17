<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * management_fees — the fee row PayoutCalculator consumes (BR-75: fee =
 * gross rent received × the AGREEMENT's snapshot rule; U5: no universal
 * commission — an absent or fee-less agreement is an explicit error).
 *
 * The agreement's rule is SNAPSHOTTED at calculation time (rate_type +
 * rate_snapshot / fixed_amount_snapshot + the agreement reference) so a
 * later agreement change never rewrites earned history. One ACTIVE fee
 * per (lease, period_month): a PARTIAL unique index (status = active)
 * while voided rows accumulate as the recompute trail.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('management_fees', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('lease_id');
            $table->unsignedBigInteger('property_management_agreement_id')->nullable();
            $table->string('agreement_reference', 60)->nullable();
            $table->string('rate_type', 20)->nullable();
            $table->decimal('rate_snapshot', 5, 2)->nullable();
            $table->decimal('fixed_amount_snapshot', 12, 2)->nullable();
            $table->date('period_month');
            $table->decimal('computed_amount', 12, 2);
            $table->string('status', 15)->default('active');
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason', 255)->nullable();
            $table->foreignId('calculated_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['workspace_id', 'id']);
            $table->foreign(['workspace_id', 'lease_id'], 'management_fees_workspace_lease_fk')
                ->references(['workspace_id', 'id'])->on('leases')->restrictOnDelete();
            $table->foreign(['workspace_id', 'property_management_agreement_id'], 'management_fees_workspace_agreement_fk')
                ->references(['workspace_id', 'id'])->on('property_management_agreements')->restrictOnDelete();

            $table->index(['workspace_id', 'lease_id', 'period_month']);
            $table->index(['period_month', 'status']);
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE management_fees ADD CONSTRAINT management_fees_amount_non_negative_check CHECK (computed_amount >= 0)');
        } else {
            DB::statement(<<<'SQL'
                CREATE TRIGGER management_fees_amount_insert_check
                BEFORE INSERT ON "management_fees"
                FOR EACH ROW WHEN NEW."computed_amount" < 0
                BEGIN SELECT RAISE(ABORT, 'computed_amount must be >= 0'); END
            SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER management_fees_amount_update_check
                BEFORE UPDATE ON "management_fees"
                FOR EACH ROW WHEN NEW."computed_amount" < 0
                BEGIN SELECT RAISE(ABORT, 'computed_amount must be >= 0'); END
            SQL);
        }

        // One ACTIVE fee per (lease, period).
        DB::statement(
            'CREATE UNIQUE INDEX "management_fees_one_active_per_period" '
            .'ON "management_fees" ("lease_id", "period_month") '
            ."WHERE \"status\" = 'active'",
        );
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE management_fees DROP CONSTRAINT IF EXISTS management_fees_amount_non_negative_check');
        } else {
            DB::statement('DROP TRIGGER IF EXISTS management_fees_amount_insert_check');
            DB::statement('DROP TRIGGER IF EXISTS management_fees_amount_update_check');
        }

        Schema::dropIfExists('management_fees');
    }
};
