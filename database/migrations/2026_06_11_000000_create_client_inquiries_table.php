<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * client_inquiries — one queue for portal inquiries and receptionist
 * walk-ins (FINAL-INTEGRATED-SCHEMA §2.5.1). An inquiry is identifiable
 * EITHER by a linked client profile OR by contact name + (phone or email)
 * — the service enforces the pair, the schema keeps every channel nullable.
 *
 * Workspace-safety: composite FKs (workspace_id, branch_id / listing_id /
 * property_id / client_profile_id) → each parent's (workspace_id, id)
 * anchor, RESTRICT — inquiry history outlives everything it references.
 * `assigned_to_user_id` is a current assignment (SET NULL); the walk-in
 * creator is evidence (created_by SET NULL per §2.5.1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_inquiries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('listing_id')->nullable();
            $table->unsignedBigInteger('property_id')->nullable();
            $table->unsignedBigInteger('client_profile_id')->nullable();
            $table->foreignId('assigned_to_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('inquiry_reference', 50);
            $table->string('contact_name', 120)->nullable();
            $table->string('contact_phone', 30)->nullable();
            $table->string('contact_email', 190)->nullable();
            $table->string('source', 15);
            $table->string('subject', 180)->nullable();
            $table->text('message')->nullable();
            $table->string('status', 30)->default('new');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['workspace_id', 'id']);
            $table->unique(['workspace_id', 'inquiry_reference']);
            $table->foreign(['workspace_id', 'branch_id'], 'client_inquiries_workspace_branch_fk')
                ->references(['workspace_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['workspace_id', 'listing_id'], 'client_inquiries_workspace_listing_fk')
                ->references(['workspace_id', 'id'])->on('property_listings')->restrictOnDelete();
            $table->foreign(['workspace_id', 'property_id'], 'client_inquiries_workspace_property_fk')
                ->references(['workspace_id', 'id'])->on('properties')->restrictOnDelete();
            $table->foreign(['workspace_id', 'client_profile_id'], 'client_inquiries_workspace_client_fk')
                ->references(['workspace_id', 'id'])->on('client_profiles')->restrictOnDelete();

            // The receptionist queue scans: status first, then the branch lane.
            $table->index(['workspace_id', 'status', 'assigned_to_user_id']);
            $table->index(['workspace_id', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_inquiries');
    }
};
