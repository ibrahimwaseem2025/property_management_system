<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * property_registrations — the owner's Apartment Registration Form
 * (FINAL-INTEGRATED-SCHEMA §2.3.3): a submission, never directly a rentable
 * record. Lifecycle ST-01: draft → submitted → under_review →
 * changes_requested → submitted … → approved / rejected / withdrawn.
 *
 * The single conversion point is approval: `approved_property_id` (UNIQUE,
 * SET NULL) + the lifecycle service's transaction. The branch is DERIVED at
 * submission from branch_service_areas (BR-20) and stays staff-adjustable;
 * composite FKs keep owner profile / branch / island in the same workspace.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('property_registrations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('owner_profile_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->foreignId('assigned_to_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('property_type_id')->constrained('property_types')->restrictOnDelete();
            $table->string('proposed_name', 180)->nullable();
            $table->string('house_name', 150)->nullable();
            $table->string('plot_name', 150)->nullable();
            $table->string('goalhi', 150)->nullable();
            $table->foreignId('island_id')->constrained('islands')->restrictOnDelete();
            $table->foreignId('local_area_id')->nullable()->constrained('local_areas')->restrictOnDelete();
            $table->text('address_details')->nullable();
            $table->smallInteger('room_count');
            $table->decimal('bathroom_count', 3, 1)->nullable();
            $table->string('furnished_status', 20);
            $table->decimal('target_monthly_rent', 12, 2);
            $table->char('currency_code', 3)->default('MVR');
            $table->string('owner_verified_phone', 30)->nullable();
            $table->string('status', 30)->default('draft');
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->unsignedBigInteger('approved_property_id')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'id']);
            // One conversion per registration… and one registration per
            // property: two registrations can never claim the same property.
            $table->unique('approved_property_id');

            // Workspace-safe conversion pointer: composite FK to the
            // properties anchor, RESTRICTive so the registration → property
            // evidence can never be lost to a hard delete (the approved
            // "SET NULL" wording is unreachable on a composite FK anyway —
            // ON DELETE SET NULL would null workspace_id too — so RESTRICT
            // is the faithful implementation of the history rule).
            $table->foreign(['workspace_id', 'approved_property_id'], 'property_registrations_workspace_approved_property_fk')
                ->references(['workspace_id', 'id'])
                ->on('properties')
                ->restrictOnDelete();

            $table->foreign(['workspace_id', 'owner_profile_id'], 'property_registrations_workspace_owner_fk')
                ->references(['workspace_id', 'id'])
                ->on('owner_profiles')
                ->restrictOnDelete();
            $table->foreign(['workspace_id', 'branch_id'], 'property_registrations_workspace_branch_fk')
                ->references(['workspace_id', 'id'])
                ->on('branches')
                ->restrictOnDelete();

            $table->index(['workspace_id', 'status', 'submitted_at']);
            $table->index(['workspace_id', 'assigned_to_user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('property_registrations');
    }
};
