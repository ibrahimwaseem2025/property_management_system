<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * maintenance_status_history — the append-only ST-07 walk (the R6
 * lease_status_history pattern): one row per status move, written
 * exclusively by MaintenanceLifecycle; rows cascade with their request;
 * created_at only. Composite child FK onto the (workspace_id, id) anchor
 * — the R3-D7 isolation doctrine.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maintenance_status_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('maintenance_request_id');
            $table->string('old_status', 15)->nullable();
            $table->string('new_status', 15);
            $table->foreignId('changed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['workspace_id', 'id']);
            $table->foreign(['workspace_id', 'maintenance_request_id'], 'maintenance_status_history_workspace_request_fk')
                ->references(['workspace_id', 'id'])->on('maintenance_requests')->cascadeOnDelete();

            $table->index(['workspace_id', 'maintenance_request_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('maintenance_status_history');
    }
};
