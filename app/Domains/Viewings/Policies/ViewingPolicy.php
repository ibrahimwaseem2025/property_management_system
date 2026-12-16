<?php

declare(strict_types=1);

namespace App\Domains\Viewings\Policies;

use App\Domains\Users\Models\User;
use App\Domains\Viewings\Models\Viewing;
use App\Domains\Workspaces\Models\Workspace;
use App\Domains\Workspaces\Support\WorkspaceContext;

/**
 * ViewingPolicy — deny-by-default authorization for the viewing surface,
 * implementing the BAC matrix:
 *
 *  - view/manage (schedule, reschedule, cancel, no-show): `manage viewings`
 *    — the front desk AND the specialists.
 *  - complete + recordFeedback: `record viewing feedback` — the specialist
 *    lane; the Receptionist is SCHEDULE-ONLY (the BAC matrix: completion
 *    and the client's verbatim words stay out of the front desk).
 *  - The owner's read is NOT here: owners see only the anonymised
 *    OwnerInsightsQuery aggregates of their own listings — raw viewing
 *    rows never reach them.
 *
 * [GATED UD-01] — branch-level authorization lands here when UD-01 is
 * approved; workspace-scoped only until then (R2/R3/R4 lineage).
 */
class ViewingPolicy
{
    /**
     * View a viewing (staff surface): `manage viewings` on the row's own
     * workspace.
     */
    public function view(User $user, Viewing $viewing, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $viewing, $workspace) && $user->can('manage viewings');
    }

    /**
     * Schedule / reschedule / cancel / no-show: `manage viewings`.
     */
    public function manage(User $user, Viewing $viewing, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $viewing, $workspace) && $user->can('manage viewings');
    }

    /**
     * Complete a visit (escort + stamp + the BR-44 minimum): requires the
     * specialist-level feedback permission — the Receptionist is
     * schedule-only (BAC matrix).
     */
    public function complete(User $user, Viewing $viewing, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $viewing, $workspace)
            && $user->can('record viewing feedback');
    }

    /**
     * Record or amend the structured feedback: same specialist permission.
     */
    public function recordFeedback(User $user, Viewing $viewing, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $viewing, $workspace)
            && $user->can('record viewing feedback');
    }

    /**
     * The assertBelongs backstop.
     */
    private function belongsToUserWorkspace(User $user, Viewing $viewing, ?Workspace $workspace = null): bool
    {
        $workspace ??= app(WorkspaceContext::class)->current();

        return $workspace !== null && (int) $viewing->workspace_id === (int) $workspace->id;
    }
}
