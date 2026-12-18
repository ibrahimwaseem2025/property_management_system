<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Policies;

use App\Domains\Acquisition\Models\ClientInquiry;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Domains\Workspaces\Support\WorkspaceContext;

/**
 * ClientInquiryPolicy — deny-by-default authorization for the inquiry
 * queue. Permission checks are workspace-scoped by Spatie teams, and the
 * workspace column check (assertBelongs → 404 pattern) is the isolation
 * backstop: a foreign workspace's row is invisible — denied, never leaked.
 *
 * [GATED UD-01] — branch-level authorization (BranchAccess::branchIdsFor +
 * a visibleTo scope) lands here when UD-01 is approved; until then the
 * module is workspace-scoped only, per the roadmap's recorded fallback
 * (R2-D1/R3-D1 lineage).
 */
class ClientInquiryPolicy
{
    /**
     * View an inquiry (queue read): `view inquiries` (or manage) on the
     * row's own workspace.
     */
    public function view(User $user, ClientInquiry $inquiry, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $inquiry, $workspace)
            && ($user->can('view inquiries') || $user->can('manage inquiries'));
    }

    /**
     * Manage (assign, progress, convert, close): `manage inquiries` — the
     * front desk's queue permission.
     */
    public function manage(User $user, ClientInquiry $inquiry, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $inquiry, $workspace) && $user->can('manage inquiries');
    }

    /**
     * The assertBelongs backstop: the row must belong to the workspace the
     * actor's permissions currently resolve against.
     */
    private function belongsToUserWorkspace(User $user, ClientInquiry $inquiry, ?Workspace $workspace = null): bool
    {
        $workspace ??= app(WorkspaceContext::class)->current();

        return $workspace !== null && (int) $inquiry->workspace_id === (int) $workspace->id;
    }
}
