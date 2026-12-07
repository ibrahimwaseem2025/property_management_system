<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Branches — the Phase 1 organisational foundation: the physical offices of a
 * housing organisation (Malé, Hulhumalé, Villingili), each belonging to exactly
 * one workspace. Row-level tenancy via the `workspace_id` FK + the
 * `BelongsToWorkspace` trait, like every other workspace-scoped table.
 *
 * Archiving is the `is_active` boolean (no SoftDeletes — a branch is
 * organisational metadata and hard delete cascades its pivot rows). The
 * optional single manager is a users FK; the manager must also be an assigned
 * branch member (enforced in BranchController, not here).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->string('name', 120);
            // Generated from the name on create (Str::slug, so "Malé" → "male"),
            // unique per workspace, immutable after creation.
            $table->string('slug', 120);
            $table->string('address')->nullable();
            // Archive = false. Archived branches stay listed (badge + filter).
            $table->boolean('is_active')->default(true);
            // One optional branch manager. Must be an assigned branch member
            // (controller invariant); nullOnDelete so removing a user never
            // cascades into organisational data.
            $table->foreignId('manager_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['workspace_id', 'slug']);
            $table->unique(['workspace_id', 'name']);
            $table->index(['workspace_id', 'is_active']);
            // Postgres does not auto-index FK columns; manager lookups
            // ("branches managed by X") use this.
            $table->index('manager_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branches');
    }
};
