<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * inquiry_status_history — the append-only walk of a client inquiry
 * (§2.5.2). Written exclusively by InquiryLifecycle; rows cascade with
 * their inquiry; created_at only — history is never updated. The child FK
 * is composite (workspace_id, inquiry_id) → the anchor, per the R3-D7
 * isolation doctrine: a history row physically cannot reference another
 * workspace's inquiry.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inquiry_status_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('inquiry_id');
            $table->string('old_status', 30)->nullable();
            $table->string('new_status', 30);
            $table->foreignId('changed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['workspace_id', 'id']);
            $table->foreign(['workspace_id', 'inquiry_id'], 'inquiry_status_history_workspace_inquiry_fk')
                ->references(['workspace_id', 'id'])->on('client_inquiries')->cascadeOnDelete();

            $table->index(['workspace_id', 'inquiry_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inquiry_status_history');
    }
};
