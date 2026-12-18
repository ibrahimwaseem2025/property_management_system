<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * match_runs — the traceability header of every matching execution
 * (§2.5.3): one row per run carrying the trigger, the criteria reference
 * (the client's preference row — the "criteria snapshot" of the approved
 * schema, SET NULL when the row is ever deleted), the evaluated/created
 * counts and the running → completed|failed outcome.
 *
 * The run is an anchor: matches reference it through the composite FK and
 * RESTRICT its deletion while recommendations exist.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('match_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('client_profile_id');
            $table->unsignedBigInteger('client_preference_id')->nullable();
            $table->string('trigger', 20);
            $table->string('status', 20)->default('running');
            $table->unsignedInteger('candidates_evaluated')->default(0);
            $table->unsignedInteger('matches_created')->default(0);
            $table->timestamp('generated_at');
            $table->foreignId('generated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['workspace_id', 'id']);
            $table->foreign(['workspace_id', 'client_profile_id'], 'match_runs_workspace_client_fk')
                ->references(['workspace_id', 'id'])->on('client_profiles')->restrictOnDelete();
            $table->foreign(['workspace_id', 'client_preference_id'], 'match_runs_workspace_preference_fk')
                ->references(['workspace_id', 'id'])->on('client_preferences')->nullOnDelete();

            $table->index(['workspace_id', 'client_profile_id', 'generated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('match_runs');
    }
};
