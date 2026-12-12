<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * properties — the approved physical record (FINAL-INTEGRATED-SCHEMA §2.3.1).
 *
 * Created ONLY from an approved registration (or seeded). There is
 * deliberately NO owner column: ownership is the dated
 * `property_ownerships` history. The workspace-safety anchor is
 * `unique(workspace_id, id)` + `unique(workspace_id, property_code)`;
 * `branch_id` is composite-FK'd to branches(workspace_id, id) so a property
 * can never point at another workspace's branch, and is derived from
 * `branch_service_areas` at approval, staff-adjustable (BR-20).
 *
 * Soft delete: an approved property is advertising history — soft-deleted
 * rows disappear from every surface but stay restorable; RESTRICTive
 * composite FKs from units/ownerships stop a true delete while referenced.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('properties', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->string('property_code', 40);
            $table->foreignId('property_type_id')->constrained('property_types')->restrictOnDelete();
            $table->string('name', 180);
            $table->text('description')->nullable();
            $table->foreignId('island_id')->constrained('islands')->restrictOnDelete();
            $table->foreignId('local_area_id')->nullable()->constrained('local_areas')->restrictOnDelete();
            // Maldivian address components.
            $table->string('house_name', 150)->nullable();
            $table->string('plot_name', 150)->nullable();
            $table->string('goalhi', 150)->nullable();
            $table->text('address_line')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->smallInteger('year_built')->nullable();
            $table->smallInteger('total_floors')->nullable();
            // Property lifecycle: condition of the whole asset — distinct
            // from unit condition, listing availability and occupancy.
            $table->string('operational_status', 30)->default('active');
            $table->unsignedBigInteger('branch_id');
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->softDeletes();
            $table->timestamps();

            // Workspace-safety anchors (the blueprint's composite pattern):
            // children may only reference THIS workspace's row, and the
            // branch must belong to the same workspace as the property.
            $table->unique(['workspace_id', 'id']);
            $table->unique(['workspace_id', 'property_code']);
            $table->foreign(['workspace_id', 'branch_id'], 'properties_workspace_branch_fk')
                ->references(['workspace_id', 'id'])
                ->on('branches')
                ->restrictOnDelete();

            // Query paths per the approved index plan.
            $table->index(['workspace_id', 'island_id']);
            $table->index(['workspace_id', 'operational_status']);
            $table->index(['workspace_id', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('properties');
    }
};
