<?php

declare(strict_types=1);

use App\Domains\Profiles\Services\ProfileWorkspaceBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Backfill profile workspaces (precursor M6) — data migration.
 *
 * Attributes every profile row to the workspace(s) where its user holds the
 * matching role (owner_profiles → `Owner`, client_profiles → `Client`) via
 * the team-scoped `model_has_roles` assignments. AD-03 semantics: a user
 * holding the role in SEVERAL workspaces gets the profile duplicated per
 * workspace. A row whose user holds the role NOWHERE is quarantined (left
 * with workspace_id = NULL and logged) — never guessed.
 *
 * The heavy lifting lives in ProfileWorkspaceBackfill so the logic is
 * testable (see ProfileRebuildMigrationTest for the end-to-end legacy
 * replay). Idempotent: only NULL-workspace rows are processed.
 */
return new class extends Migration
{
    public function up(): void
    {
        $report = app(ProfileWorkspaceBackfill::class)->run();

        foreach ($report['quarantined'] as $profileId) {
            Log::warning('profile-workspace-backfill: quarantined profile', [
                'profile_id' => $profileId,
                'reason' => 'user holds the matching role in no workspace',
            ]);
        }
    }

    public function down(): void
    {
        // Data migration: the reverse of attribution is removing the AD-03
        // duplicate rows (keeping the earliest per user) and resetting the
        // attribution of every survivor to NULL — the pre-backfill shape.
        foreach (['owner_profiles', 'client_profiles'] as $table) {
            DB::delete(
                sprintf(
                    'DELETE FROM "%s" WHERE "id" NOT IN (
                        SELECT MIN("id") FROM "%s" GROUP BY "user_id"
                    )',
                    $table,
                    $table,
                ),
            );

            DB::statement(
                sprintf('UPDATE "%s" SET "workspace_id" = NULL', $table),
            );
        }
    }
};
