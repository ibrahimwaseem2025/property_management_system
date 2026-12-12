<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * property_registration_history — the append-only status walk of a
 * registration (FINAL-INTEGRATED-SCHEMA §2.3.4). Every lifecycle write the
 * PropertyLifecycle service performs leaves one row here: old status, new
 * status, actor, remarks (rejection reasons and change requests travel in
 * remarks so the history is self-contained). Rows cascade with their
 * registration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('property_registration_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->foreignId('registration_id')->constrained('property_registrations')->cascadeOnDelete();
            $table->string('old_status', 30)->nullable();
            $table->string('new_status', 30);
            $table->foreignId('changed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('remarks')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['workspace_id', 'registration_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('property_registration_history');
    }
};
