<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * maintenance_requests — the ST-07 repair record (data-dictionary §8.1,
 * assignment Phase R8). Scope W + B: a request is handled by the
 * PROPERTY's branch (BR-81 — branch_id is derived at submission, never
 * staff-adjustable). The lease_id is the active-lease context (nullable —
 * owner/staff reports carry none). `reported_by_user_id` is the client,
 * owner or staff reporter (BR-80 gates live in MaintenanceLifecycle).
 *
 * Portal visibility flags (assignment): `is_owner_visible` /
 * `is_client_visible` let staff narrow WHO sees the request on the
 * portal — the BR-82 update visibility rides on top of these.
 *
 * No soft delete: submitted→…→closed/cancelled are the terminal states;
 * the history and updates keep the walk (the R6 lease doctrine).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maintenance_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('property_id');
            $table->unsignedBigInteger('lease_id')->nullable();
            $table->foreignId('reported_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('category', 20);
            $table->string('priority', 10)->default('normal');
            $table->string('title', 160);
            $table->text('description');
            $table->string('status', 15)->default('submitted');
            $table->foreignId('assigned_to_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('triaged_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->text('resolution_notes')->nullable();
            $table->boolean('is_owner_visible')->default(true);
            $table->boolean('is_client_visible')->default(true);
            $table->timestamps();

            $table->unique(['workspace_id', 'id']);
            $table->foreign(['workspace_id', 'branch_id'], 'maintenance_requests_workspace_branch_fk')
                ->references(['workspace_id', 'id'])->on('branches')->restrictOnDelete();
            $table->foreign(['workspace_id', 'property_id'], 'maintenance_requests_workspace_property_fk')
                ->references(['workspace_id', 'id'])->on('properties')->restrictOnDelete();
            // Active-lease context. Composite onto the anchor — a context
            // can never cross workspaces. Same de-facto semantics as the
            // R6 leases.application_id composite SET NULL: the anchor
            // column is NOT NULL, so a parent delete is refused (≈RESTRICT)
            // and the provenance never silently detaches.
            $table->foreign(['workspace_id', 'lease_id'], 'maintenance_requests_workspace_lease_fk')
                ->references(['workspace_id', 'id'])->on('leases')->nullOnDelete();

            // The triage board (physical-schema §: (branch_id, status,
            // priority) under the workspace anchor).
            $table->index(['workspace_id', 'branch_id', 'status', 'priority']);
            $table->index(['workspace_id', 'property_id']);
            $table->index(['workspace_id', 'lease_id']);
            $table->index('status');
        });

        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            DB::statement("ALTER TABLE maintenance_requests ADD CONSTRAINT maintenance_requests_category_check CHECK (category IN ('plumbing','electrical','appliance','structural','furniture','other'))");
            DB::statement("ALTER TABLE maintenance_requests ADD CONSTRAINT maintenance_requests_priority_check CHECK (priority IN ('low','normal','high','urgent'))");
            DB::statement("ALTER TABLE maintenance_requests ADD CONSTRAINT maintenance_requests_status_check CHECK (status IN ('submitted','triaged','assigned','in_progress','resolved','closed','cancelled'))");
        } else {
            foreach ([
                'maintenance_requests_category_insert_check' => ["NEW.\"category\" NOT IN ('plumbing','electrical','appliance','structural','furniture','other')", 'category must be one of plumbing, electrical, appliance, structural, furniture, other'],
                'maintenance_requests_priority_insert_check' => ["NEW.\"priority\" NOT IN ('low','normal','high','urgent')", 'priority must be one of low, normal, high, urgent'],
                'maintenance_requests_status_insert_check' => ["NEW.\"status\" NOT IN ('submitted','triaged','assigned','in_progress','resolved','closed','cancelled')", 'status must be a legal ST-07 state'],
            ] as $name => [$when, $message]) {
                DB::statement(<<<SQL
                    CREATE TRIGGER {$name}
                    BEFORE INSERT ON "maintenance_requests"
                    FOR EACH ROW WHEN {$when}
                    BEGIN SELECT RAISE(ABORT, '{$message}'); END
                SQL);
            }
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE maintenance_requests DROP CONSTRAINT IF EXISTS maintenance_requests_category_check');
            DB::statement('ALTER TABLE maintenance_requests DROP CONSTRAINT IF EXISTS maintenance_requests_priority_check');
            DB::statement('ALTER TABLE maintenance_requests DROP CONSTRAINT IF EXISTS maintenance_requests_status_check');
        } else {
            DB::statement('DROP TRIGGER IF EXISTS maintenance_requests_category_insert_check');
            DB::statement('DROP TRIGGER IF EXISTS maintenance_requests_priority_insert_check');
            DB::statement('DROP TRIGGER IF EXISTS maintenance_requests_status_insert_check');
        }

        Schema::dropIfExists('maintenance_requests');
    }
};
