<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * property_matches — individual traceable recommendations (§2.5.4). A match
 * is NEVER a reservation or lease: `converted` is written only by the lease
 * service in R6, and the row never mutates a listing or a unit.
 *
 * One LIVE recommendation per (listing, client) — UNIQUE(listing_id,
 * client_profile_id) — and a rerun REFRESHES the row (score/reason) instead
 * of duplicating it. `match_run_id` is NULL for staff-created manual
 * matches; a run row is RESTRICTed while matches reference it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('property_matches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('match_run_id')->nullable();
            $table->unsignedBigInteger('client_profile_id');
            $table->unsignedBigInteger('client_preference_id')->nullable();
            $table->unsignedBigInteger('listing_id');
            $table->unsignedBigInteger('property_unit_id');
            $table->decimal('match_score', 5, 2)->nullable();
            $table->json('match_reason')->nullable();
            $table->string('match_source', 30);
            $table->string('status', 30)->default('suggested');
            $table->timestamp('generated_at');
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // One live recommendation per client per listing — a GLOBAL pair
            // (both rows are workspace-scoped already, so the pair spans the
            // whole deployment; §2.5.4 keys).
            $table->unique(['listing_id', 'client_profile_id']);
            $table->foreign(['workspace_id', 'match_run_id'], 'property_matches_workspace_run_fk')
                ->references(['workspace_id', 'id'])->on('match_runs')->restrictOnDelete();
            $table->foreign(['workspace_id', 'client_profile_id'], 'property_matches_workspace_client_fk')
                ->references(['workspace_id', 'id'])->on('client_profiles')->restrictOnDelete();
            $table->foreign(['workspace_id', 'client_preference_id'], 'property_matches_workspace_preference_fk')
                ->references(['workspace_id', 'id'])->on('client_preferences')->nullOnDelete();
            $table->foreign(['workspace_id', 'listing_id'], 'property_matches_workspace_listing_fk')
                ->references(['workspace_id', 'id'])->on('property_listings')->restrictOnDelete();
            $table->foreign(['workspace_id', 'property_unit_id'], 'property_matches_workspace_unit_fk')
                ->references(['workspace_id', 'id'])->on('property_units')->restrictOnDelete();

            $table->index(['workspace_id', 'client_profile_id', 'status']);
            $table->index(['workspace_id', 'listing_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('property_matches');
    }
};
