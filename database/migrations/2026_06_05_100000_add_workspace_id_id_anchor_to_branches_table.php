<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Branches — workspace anchor (master blueprint §1.2 / §2.1).
 *
 * Adds the composite `unique(workspace_id, id)` anchor so later workspace-owned
 * tables can build composite foreign keys of the shape
 * (workspace_id, parent_id) → parent(workspace_id, id). That is what makes
 * workspace consistency a DATABASE invariant instead of only an application
 * one — branch_service_areas (added in this phase) is the first consumer:
 * a coverage row can physically never point at another workspace's branch.
 *
 * Purely additive index; no data or existing behaviour changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table): void {
            $table->unique(['workspace_id', 'id'], 'branches_workspace_id_id_anchor');
        });
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table): void {
            $table->dropUnique('branches_workspace_id_id_anchor');
        });
    }
};
