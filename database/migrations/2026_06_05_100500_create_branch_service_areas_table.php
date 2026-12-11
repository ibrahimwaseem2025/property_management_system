<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Branch service areas — branch location coverage (master blueprint §2.5).
 *
 * The configurable mapping "which islands does each operational branch
 * cover": later phases resolve the right branch for a property location from
 * this table instead of hardcoding geography into the application.
 *
 * Workspace-safe BY DATABASE INVARIANT: the composite FK
 * (workspace_id, branch_id) → branches(workspace_id, id) — built on the
 * branch anchor added earlier in this phase — makes a row pointing at
 * another workspace's branch physically impossible. `branch_id` therefore
 * carries no separate plain FK: the composite FK both guarantees existence
 * and cascades the coverage row with its branch.
 *
 * `unique(workspace_id, branch_id, island_id)` — one coverage row per island
 * per branch; the same island may be covered by several branches (and the
 * same branch by several islands).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branch_service_areas', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('branch_id');
            $table->foreignId('island_id')->constrained('islands')->cascadeOnDelete();
            $table->timestamps();

            // The blueprint's workspace-safety anchor: branch must belong to
            // the same workspace as the coverage row.
            $table->foreign(['workspace_id', 'branch_id'], 'branch_service_areas_workspace_branch_fk')
                ->references(['workspace_id', 'id'])
                ->on('branches')
                ->cascadeOnDelete();

            $table->unique(['workspace_id', 'branch_id', 'island_id']);
            // Reverse lookups ("which branches cover this island?") — Postgres
            // does not auto-index FK columns.
            $table->index('island_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_service_areas');
    }
};
