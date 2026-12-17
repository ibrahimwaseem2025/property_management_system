<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * maintenance_costs — the repair-invoice ledger against a request
 * (assignment R8; the planning data dictionary §8.1 did not carry a cost
 * table — the assignment's migration list is authoritative and §8 is
 * rewritten accordingly).
 *
 * A cost is RECORDED by a staff member, then APPROVED by a different one
 * (four-eyes at the service level — the recorder cannot approve their own
 * row). Approval is the immutability line: an approved cost refuses every
 * update and delete at the model level — the owner-reimbursement audit
 * trail must never be rewritten after the Branch Manager signed it off.
 * Before approval the row stays correctable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maintenance_costs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('maintenance_request_id');
            $table->foreignId('recorded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('description', 255);
            $table->string('vendor', 120)->nullable();
            $table->string('reference', 80)->nullable();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'id']);
            $table->foreign(['workspace_id', 'maintenance_request_id'], 'maintenance_costs_workspace_request_fk')
                ->references(['workspace_id', 'id'])->on('maintenance_requests')->restrictOnDelete();

            $table->index(['workspace_id', 'maintenance_request_id']);
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE maintenance_costs ADD CONSTRAINT maintenance_costs_amount_positive_check CHECK (amount > 0)');
        } else {
            foreach (['insert', 'update'] as $event) {
                DB::statement(<<<SQL
                    CREATE TRIGGER maintenance_costs_amount_{$event}_check
                    BEFORE {$event} ON "maintenance_costs"
                    FOR EACH ROW WHEN NEW."amount" <= 0
                    BEGIN SELECT RAISE(ABORT, 'amount must be > 0'); END
                SQL);
            }
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE maintenance_costs DROP CONSTRAINT IF EXISTS maintenance_costs_amount_positive_check');
        } else {
            DB::statement('DROP TRIGGER IF EXISTS maintenance_costs_amount_insert_check');
            DB::statement('DROP TRIGGER IF EXISTS maintenance_costs_amount_update_check');
        }

        Schema::dropIfExists('maintenance_costs');
    }
};
