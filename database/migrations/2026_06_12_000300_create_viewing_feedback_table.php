<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * viewing_feedback — one structured feedback record per completed viewing
 * (§2.6.3, UNIQUE(viewing_id)). Privacy by construction: the verbatim
 * client words live in `comments` (STAFF-ONLY policy — never serialized to
 * owners); the owner sees only `owner_summary` (staff-written, anonymised)
 * and the reason categories.
 *
 * BR-44: a viewing cannot be completed without the `interested` flag at
 * minimum — ViewingLifecycle enforces it inside the completion transaction.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('viewing_feedback', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('viewing_id');
            $table->boolean('interested')->nullable();
            $table->string('sentiment', 20)->nullable();
            $table->text('comments')->nullable();
            $table->text('owner_summary')->nullable();
            $table->unsignedBigInteger('submitted_by_client_profile_id')->nullable();
            $table->foreignId('recorded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['workspace_id', 'id']);
            $table->unique('viewing_id');
            $table->foreign(['workspace_id', 'viewing_id'], 'viewing_feedback_workspace_viewing_fk')
                ->references(['workspace_id', 'id'])->on('viewings')->cascadeOnDelete();
            $table->foreign(['workspace_id', 'submitted_by_client_profile_id'], 'viewing_feedback_workspace_submitter_fk')
                ->references(['workspace_id', 'id'])->on('client_profiles')->nullOnDelete();

            $table->index(['workspace_id', 'viewing_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('viewing_feedback');
    }
};
