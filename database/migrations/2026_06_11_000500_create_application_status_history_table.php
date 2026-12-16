<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * application_status_history — the append-only ST-03 walk of a rental
 * application (§2.5.6). Written exclusively by ApplicationLifecycle (and
 * by the lease service's R6 conversion/not-selected stamps, through the
 * same service); rows cascade with their application; created_at only.
 * Composite child FK onto the (workspace_id, id) anchor — R3-D7 doctrine.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('application_status_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('application_id');
            $table->string('old_status', 30)->nullable();
            $table->string('new_status', 30);
            $table->foreignId('changed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['workspace_id', 'id']);
            $table->foreign(['workspace_id', 'application_id'], 'application_status_history_workspace_application_fk')
                ->references(['workspace_id', 'id'])->on('rental_applications')->cascadeOnDelete();

            $table->index(['workspace_id', 'application_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('application_status_history');
    }
};
