<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * viewings — one escorted visit, one row (FINAL-INTEGRATED-SCHEMA §2.6.1).
 * The listing, property, unit, client and branch are snapshot composite
 * FKs (RESTRICT — a viewing is provenance for the owner insights); the
 * escort is a staff user (RESTRICT — the completion evidence must outlive
 * account churn), `staff_notes` is staff-private (never owner-facing).
 *
 * Owner dashboards derive counts/percentages from these rows — no counter
 * columns anywhere. Repeats are separate rows (each escorted visit counts).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('viewings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('listing_id');
            $table->unsignedBigInteger('property_id');
            $table->unsignedBigInteger('property_unit_id');
            $table->unsignedBigInteger('client_profile_id');
            $table->unsignedBigInteger('branch_id');
            $table->foreignId('staff_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('inquiry_id')->nullable();
            $table->string('viewing_reference', 50);
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('status', 30)->default('scheduled');
            $table->text('staff_notes')->nullable();
            $table->string('cancellation_reason', 255)->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'id']);
            $table->unique(['workspace_id', 'viewing_reference']);
            $table->foreign(['workspace_id', 'listing_id'], 'viewings_workspace_listing_fk')
                ->references(['workspace_id', 'id'])->on('property_listings')->restrictOnDelete();
            $table->foreign(['workspace_id', 'property_id'], 'viewings_workspace_property_fk')
                ->references(['workspace_id', 'id'])->on('properties')->restrictOnDelete();
            $table->foreign(['workspace_id', 'property_unit_id'], 'viewings_workspace_unit_fk')
                ->references(['workspace_id', 'id'])->on('property_units')->restrictOnDelete();
            $table->foreign(['workspace_id', 'client_profile_id'], 'viewings_workspace_client_fk')
                ->references(['workspace_id', 'id'])->on('client_profiles')->restrictOnDelete();
            $table->foreign(['workspace_id', 'branch_id'], 'viewings_workspace_branch_fk')
                ->references(['workspace_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['workspace_id', 'inquiry_id'], 'viewings_workspace_inquiry_fk')
                ->references(['workspace_id', 'id'])->on('client_inquiries')->nullOnDelete();

            $table->index(['workspace_id', 'listing_id', 'scheduled_at']);
            $table->index(['workspace_id', 'client_profile_id', 'scheduled_at']);
            $table->index(['workspace_id', 'staff_user_id', 'scheduled_at']);
            $table->index(['workspace_id', 'branch_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('viewings');
    }
};
