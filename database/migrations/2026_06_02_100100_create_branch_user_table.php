<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Branch staff assignments — the Branch ↔ User pivot (mirrors the
 * `workspace_user` shape: composite primary key + timestamps). A user may be
 * assigned to several branches of the same workspace; rows die with their
 * branch or their user (both cascades).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branch_user', function (Blueprint $table): void {
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['branch_id', 'user_id']);
            // Reverse lookups ("which branches is this user assigned to?")
            // without a full scan.
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_user');
    }
};
