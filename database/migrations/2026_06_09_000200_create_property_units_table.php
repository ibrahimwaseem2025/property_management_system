<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * property_units — the rentable unit (FINAL-INTEGRATED-SCHEMA §2.3.2).
 *
 * `operational_status` is the unit's CONDITION (active / under_maintenance /
 * unavailable / retired) — deliberately distinct from listing availability
 * (R3, lives on property_listings) and actual occupancy (derived from the
 * active lease in R6, never stored). A standalone apartment is one property
 * with exactly one unit.
 *
 * Workspace-safety: composite FK (workspace_id, property_id) →
 * properties(workspace_id, id) RESTRICT; unit codes unique per property.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('property_units', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('property_id');
            $table->string('unit_code', 50);
            $table->smallInteger('floor_number')->nullable();
            $table->smallInteger('bedrooms');
            $table->decimal('bathrooms', 3, 1)->nullable();
            $table->decimal('area_sqm', 10, 2)->nullable();
            $table->string('furnished_status', 20);
            $table->string('operational_status', 30)->default('active');
            $table->softDeletes();
            $table->timestamps();

            $table->unique(['workspace_id', 'id']);
            $table->unique(['workspace_id', 'property_id', 'unit_code']);
            $table->foreign(['workspace_id', 'property_id'], 'property_units_workspace_property_fk')
                ->references(['workspace_id', 'id'])
                ->on('properties')
                ->restrictOnDelete();

            $table->index(['workspace_id', 'operational_status']);
            $table->index(['workspace_id', 'bedrooms']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('property_units');
    }
};
