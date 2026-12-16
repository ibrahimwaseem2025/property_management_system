<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * viewing_status_history — the append-only ST-04 walk of a viewing
 * (§2.6.2). Written exclusively by ViewingLifecycle; rows cascade with
 * their viewing; created_at only. Composite child FK onto the
 * (workspace_id, id) anchor — the R3-D7 isolation doctrine.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('viewing_status_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('viewing_id');
            $table->string('old_status', 30)->nullable();
            $table->string('new_status', 30);
            $table->foreignId('changed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['workspace_id', 'id']);
            $table->foreign(['workspace_id', 'viewing_id'], 'viewing_status_history_workspace_viewing_fk')
                ->references(['workspace_id', 'id'])->on('viewings')->cascadeOnDelete();

            $table->index(['workspace_id', 'viewing_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('viewing_status_history');
    }
};
