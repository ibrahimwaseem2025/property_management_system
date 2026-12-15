<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * listing_status_history — the append-only walk of a listing
 * (FINAL-INTEGRATED-SCHEMA §2.4.2). Written exclusively by ListingLifecycle
 * (and, later, the R4/R6 availability writers); every row records the
 * publication or availability transition, the actor (NULL for scheduled
 * system transitions) and the reason. Rows cascade with their listing;
 * created_at only — history is never updated.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('listing_status_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('listing_id');
            $table->string('old_status', 30)->nullable();
            $table->string('new_status', 30);
            $table->foreignId('changed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->timestamp('created_at')->nullable();

            // Composite child FK (workspace_id, listing_id) → the listing's
            // (workspace_id, id) anchor: a history row physically cannot
            // reference another workspace's listing (§8 isolation doctrine;
            // strengthened beyond §2.4.2's simple FK, recorded R3-D7).
            $table->unique(['workspace_id', 'id']);
            $table->foreign(['workspace_id', 'listing_id'], 'listing_status_history_workspace_listing_fk')
                ->references(['workspace_id', 'id'])
                ->on('property_listings')
                ->cascadeOnDelete();

            $table->index(['workspace_id', 'listing_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('listing_status_history');
    }
};
