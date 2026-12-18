<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * maintenance_updates — the BR-82 timeline: `public` (client/owner
 * readable) or `internal` (staff only) progress notes, each optionally
 * logging the from/to status transition it accompanied. The timeline is
 * PRESERVED (UC-17): rows are append-only — created_at only, no update
 * or delete path (the model throws; a tamper attempt dies loudly).
 *
 * Author is RESTRICT: a staff member's departure must not erase the
 * narrative of a repair.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maintenance_updates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->unsignedBigInteger('maintenance_request_id');
            $table->foreignId('author_user_id')->constrained('users')->restrictOnDelete();
            $table->string('visibility', 10)->default('public');
            $table->string('from_status', 15)->nullable();
            $table->string('to_status', 15)->nullable();
            $table->text('body');
            $table->timestamp('created_at')->nullable();

            $table->unique(['workspace_id', 'id']);
            $table->foreign(['workspace_id', 'maintenance_request_id'], 'maintenance_updates_workspace_request_fk')
                ->references(['workspace_id', 'id'])->on('maintenance_requests')->cascadeOnDelete();

            $table->index(['workspace_id', 'maintenance_request_id', 'visibility', 'created_at']);
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE maintenance_updates ADD CONSTRAINT maintenance_updates_visibility_check CHECK (visibility IN ('public','internal'))");
        } else {
            DB::statement(<<<'SQL'
                CREATE TRIGGER maintenance_updates_visibility_insert_check
                BEFORE INSERT ON "maintenance_updates"
                FOR EACH ROW WHEN NEW."visibility" NOT IN ('public','internal')
                BEGIN SELECT RAISE(ABORT, 'visibility must be public or internal'); END
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE maintenance_updates DROP CONSTRAINT IF EXISTS maintenance_updates_visibility_check');
        } else {
            DB::statement('DROP TRIGGER IF EXISTS maintenance_updates_visibility_insert_check');
        }

        Schema::dropIfExists('maintenance_updates');
    }
};
