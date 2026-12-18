<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * security_deposits — the per-lease deposit LIABILITY (BR-74: a liability
 * to the tenant, never income). Created by R6's activation seam (one row
 * per lease — UNIQUE); movements live in deposit_transactions and the
 * cached totals MUST always equal Σ movements (DepositService asserts the
 * equality inside the writing transaction — a tampered cache refuses the
 * write instead of baking the drift in).
 *
 * total_refunded is kept beside deducted so balance = deposited −
 * deducted − refunded stays a single readable invariant.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('security_deposits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('lease_id');
            $table->char('currency_code', 3)->default('MVR');
            $table->decimal('total_deposited', 12, 2)->default(0);
            $table->decimal('total_deducted', 12, 2)->default(0);
            $table->decimal('total_refunded', 12, 2)->default(0);
            $table->decimal('balance', 12, 2)->default(0);
            $table->timestamps();

            $table->unique(['workspace_id', 'id']);
            $table->unique(['workspace_id', 'lease_id']);
            $table->foreign(['workspace_id', 'lease_id'], 'security_deposits_workspace_lease_fk')
                ->references(['workspace_id', 'id'])->on('leases')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('security_deposits');
    }
};
