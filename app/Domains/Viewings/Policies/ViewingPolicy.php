<?php

declare(strict_types=1);

namespace App\Domains\Viewings\Policies;

use App\Domains\Branches\Services\BranchAccess;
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
 * [GATED UD-01] — branch-level authorization rides EVERY staff permission
 * path (BranchAccess::canAccess on the row's branch): a restricted staff
 * member's branch allow-list is deny-by-default, and an unrestricted
 * workspace Admin / super admin sees every branch. There is no owner or
 * client identity path here — the owner surface is the OwnerInsightsQuery
 * aggregates route, never a raw viewing row.
 */
class ViewingPolicy
{
    /**
     * View a viewing (staff surface): `manage viewings` on the row's own
     * workspace and branch.
     */
    public function view(User $user, Viewing $viewing, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $viewing, $workspace)
            && $user->can('manage viewings')
            && app(BranchAccess::class)->canAccess($user, $viewing->branch_id, $viewing->workspace_id);
    }

    /**
     * Schedule / reschedule / cancel / no-show: `manage viewings`.
     */
    public function manage(User $user, Viewing $viewing, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $viewing, $workspace)
            && $user->can('manage viewings')
            && app(BranchAccess::class)->canAccess($user, $viewing->branch_id, $viewing->workspace_id);
    }

    /**
     * Complete a visit (escort + stamp + the BR-44 minimum): requires the
     * specialist-level feedback permission — the Receptionist is
     * schedule-only (BAC matrix).
     */
    public function complete(User $user, Viewing $viewing, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $viewing, $workspace)
            && $user->can('record viewing feedback')
            && app(BranchAccess::class)->canAccess($user, $viewing->branch_id, $viewing->workspace_id);
    }

    /**
     * Record or amend the structured feedback: same specialist permission.
     */
    public function recordFeedback(User $user, Viewing $viewing, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $viewing, $workspace)
            && $user->can('record viewing feedback')
            && app(BranchAccess::class)->canAccess($user, $viewing->branch_id, $viewing->workspace_id);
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
