<?php

declare(strict_types=1);

namespace App\Domains\Profiles\Services;

use App\Domains\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Attributes every profile row to the workspace(s) where its user holds the
 * matching role (owner_profiles → `Owner`, client_profiles → `Client`),
 * reading the team-scoped model_has_roles assignments (precursor M6).
 *
 * AD-03 semantics: a user holding the role in SEVERAL workspaces gets the
 * profile duplicated per workspace. A row whose user holds the role NOWHERE
 * is quarantined — left with workspace_id = NULL, counted in the report and
 * logged by the caller; it then blocks finalize via V1. Nothing is guessed.
 *
 * Idempotent: only NULL-workspace rows are processed.
 *
 * @return array{attached: int, duplicated: int, quarantined: array<int, int>}
 */
final class ProfileWorkspaceBackfill
{
    private const TABLE_ROLES = [
        'owner_profiles' => 'Owner',
        'client_profiles' => 'Client',
    ];

    /**
     * @return array{attached: int, duplicated: int, quarantined: array<int, int>}
     */
    public function run(): array
    {
        $attached = 0;
        $duplicated = 0;
        /** @var array<int, int> $quarantined */
        $quarantined = [];

        foreach (self::TABLE_ROLES as $table => $roleName) {
            $rows = DB::table($table)
                ->whereNull('workspace_id')
                ->orderBy('id')
                ->get(['id', 'user_id']);

            $teamKey = config('permission.column_names.team_foreign_key');
            $mhrTable = config('permission.table_names.model_has_roles');

            foreach ($rows as $row) {
                $workspaceIds = DB::table('model_has_roles as mhr')
                    ->join('roles as r', 'r.id', '=', 'mhr.role_id')
                    ->where('r.name', $roleName)
                    // Spatie stores the morph alias the assignment captured
                    // (legacy App\Models\User strings) — compare via
                    // getMorphClass(), never a hardcoded literal.
                    ->where('mhr.model_type', (new User)->getMorphClass())
                    ->where('mhr.model_id', $row->user_id)
                    ->whereNotNull("mhr.{$teamKey}")
                    ->pluck("mhr.{$teamKey}")
                    ->unique()
                    ->values();

                if ($workspaceIds->isEmpty()) {
                    $quarantined[] = $row->id;

                    continue;
                }

                // Single workspace: attach. Several: keep the first row here
                // and duplicate for the remaining workspaces (AD-03).
                $first = true;
                foreach ($workspaceIds as $workspaceId) {
                    if ($first) {
                        DB::table($table)->where('id', $row->id)->update(['workspace_id' => $workspaceId]);
                        $attached++;
                        $first = false;

                        continue;
                    }

                    $original = (array) DB::table($table)->where('id', $row->id)->first();
                    unset($original['id']);
                    $original['workspace_id'] = $workspaceId;
                    $original['created_at'] = now();
                    $original['updated_at'] = now();

                    DB::table($table)->insert($original);
                    $duplicated++;
                }
            }
        }

        if ($quarantined !== []) {
            Log::warning('profile-workspace-backfill: quarantined profiles (role held nowhere)', [
                'count' => count($quarantined),
                'profile_ids' => $quarantined,
            ]);
        }

        return ['attached' => $attached, 'duplicated' => $duplicated, 'quarantined' => $quarantined];
    }
}
