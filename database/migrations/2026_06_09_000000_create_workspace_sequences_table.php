<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * workspace_sequences — race-free allocation of per-workspace human
 * references (FINAL-INTEGRATED-SCHEMA §2.1.1): property codes here;
 * listing/inquiry/application/viewing/lease/payment/deposit/payout
 * references in the later phases that need them.
 *
 * Allocation is never a read-then-write: the ReferenceAllocator issues a
 * single atomic `UPDATE … SET current_value = current_value + 1` (pg adds
 * RETURNING). Row creation is lazy with a unique-violation retry, so two
 * racing first-time allocations converge on one row.
 *
 * `unique(workspace_id, sequence_type)` — one counter per workspace per
 * reference kind. The counter is monotonic and never decremented; gaps are
 * acceptable (a consumer transaction that rolls back takes its increment
 * with it).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workspace_sequences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->string('sequence_type', 40);
            $table->string('prefix', 20)->nullable();
            $table->unsignedBigInteger('current_value')->default(0);
            $table->string('reset_period', 20)->nullable(); // reserved (yearly reset if ever required)
            $table->timestamps();

            $table->unique(['workspace_id', 'sequence_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_sequences');
    }
};
