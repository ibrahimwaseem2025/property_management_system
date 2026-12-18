<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * owner_payout_status_history — the payout's state walk (calculated →
 * approved → paid; the void path from calculated/approved). The same
 * restrictive audit-history pattern as listing_status_history (R3) and
 * lease_status_history (R6): RESTRICTive FKs, nothing cascades away, the
 * who/why of every state change survives the payout itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_payout_status_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('owner_payout_id');
            $table->string('from_status', 15)->nullable();
            $table->string('to_status', 15);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('reason', 255)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['workspace_id', 'id']);
            $table->foreign(['workspace_id', 'owner_payout_id'], 'owner_payout_history_workspace_payout_fk')
                ->references(['workspace_id', 'id'])->on('owner_payouts')->cascadeOnDelete();

            $table->index(['owner_payout_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_payout_status_history');
    }
};
