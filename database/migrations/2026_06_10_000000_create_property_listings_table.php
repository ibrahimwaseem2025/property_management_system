<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * property_listings — the client-visible advertisement of a unit
 * (FINAL-INTEGRATED-SCHEMA §2.4.1), deliberately separate from the property
 * record, the unit's CONDITION and the actual occupancy (the three-state
 * rule, §7.2):
 *
 *  - unit operational_status  = physical condition (staff-managed, R2);
 *  - listing availability_status = the OFFER state — `available` default;
 *    `reserved` written by the application service (R4); `rented`/`available`
 *    written ONLY by the lease service (R6); `under_maintenance` mirrors the
 *    unit when staff mark it;
 *  - occupancy = derived from the active lease, stored nowhere.
 *
 * Workspace-safety: composite FKs (workspace_id, property_id / property_unit_id /
 * owner_profile_id / branch_id) → each parent's (workspace_id, id) anchor,
 * all RESTRICT — business history. `listing_reference` is unique per
 * workspace (LST-<branch>-00001 style, from workspace_sequences).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('property_listings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('property_id');
            $table->unsignedBigInteger('property_unit_id');
            $table->unsignedBigInteger('owner_profile_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('listing_reference', 50);
            $table->string('title', 180);
            $table->text('description')->nullable();
            $table->decimal('monthly_rent', 12, 2);
            $table->char('currency_code', 3)->default('MVR');
            $table->smallInteger('minimum_lease_months')->nullable();
            $table->smallInteger('maximum_lease_months')->nullable();
            $table->string('availability_status', 30)->default('available');
            $table->string('publication_status', 30)->default('draft');
            $table->date('available_from')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['workspace_id', 'id']);
            $table->unique(['workspace_id', 'listing_reference']);
            $table->foreign(['workspace_id', 'property_id'], 'property_listings_workspace_property_fk')
                ->references(['workspace_id', 'id'])
                ->on('properties')
                ->restrictOnDelete();
            $table->foreign(['workspace_id', 'property_unit_id'], 'property_listings_workspace_unit_fk')
                ->references(['workspace_id', 'id'])
                ->on('property_units')
                ->restrictOnDelete();
            $table->foreign(['workspace_id', 'owner_profile_id'], 'property_listings_workspace_owner_fk')
                ->references(['workspace_id', 'id'])
                ->on('owner_profiles')
                ->restrictOnDelete();
            $table->foreign(['workspace_id', 'branch_id'], 'property_listings_workspace_branch_fk')
                ->references(['workspace_id', 'id'])
                ->on('branches')
                ->restrictOnDelete();

            // The search scan: publication + availability is the pair every
            // portal filter reads first.
            $table->index(['workspace_id', 'publication_status', 'availability_status']);
            $table->index(['workspace_id', 'monthly_rent']);
            $table->index(['workspace_id', 'branch_id']);
            $table->index(['workspace_id', 'property_unit_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('property_listings');
    }
};
