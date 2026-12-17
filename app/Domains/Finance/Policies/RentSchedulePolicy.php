<?php

declare(strict_types=1);

namespace App\Domains\Finance\Policies;

use App\Domains\Finance\Models\RentSchedule;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Domains\Workspaces\Support\WorkspaceContext;

/**
 * RentSchedulePolicy — deny-by-default staff access (`view finance`) and
 * the client's identity-based self-read: the schedule rows of THEIR lease
 * only, with the derived balances (BR-77). Branch-level authorization
 * lands with UD-01; workspace-scoped until then (R2-R6 lineage).
 */
class RentSchedulePolicy
{
    public function view(User $user, RentSchedule $schedule, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $schedule->workspace_id, $workspace)
            && ($user->can('view finance') || $user->can('record payments'));
    }

    /**
     * The client's own read: the schedule's lease belongs to the actor's
     * workspace-scoped client profile.
     */
    public function viewOwn(User $user, RentSchedule $schedule, ?Workspace $workspace = null): bool
    {
        if (! $this->belongsToUserWorkspace($user, $schedule->workspace_id, $workspace)) {
            return false;
        }

        return ClientProfile::query()
            ->where('workspace_id', $schedule->workspace_id)
            ->where('user_id', $user->id)
            ->whereKey($schedule->lease->client_profile_id)
            ->exists();
    }

    private function belongsToUserWorkspace(User $user, int $rowWorkspaceId, ?Workspace $workspace = null): bool
    {
        $workspace ??= app(WorkspaceContext::class)->current();

        return $workspace !== null && (int) $rowWorkspaceId === (int) $workspace->id;
    }
}
