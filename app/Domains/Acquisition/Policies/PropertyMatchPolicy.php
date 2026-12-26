<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Policies;

use App\Domains\Acquisition\Models\PropertyMatch;
use App\Domains\Branches\Services\BranchAccess;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Domains\Workspaces\Support\WorkspaceContext;

/**
 * PropertyMatchPolicy — deny-by-default authorization for the match queue
 * (the specialist's work list). `manage matches` gates both the view and
 * the follow-up actions — the queue has no read-only audience in the
 * approved matrix (the front desk sees inquiries, not matches).
 *
 * UD-01 — a match owns no branch; the branch boundary resolves through
 * the referenced LISTING's branch (guarded: a missing listing denies
 * restricted staff by default). Unrestricted admins see every row.
 */
class PropertyMatchPolicy
{
    /**
     * View a recommendation: `manage matches` on the row's own workspace.
     */
    public function view(User $user, PropertyMatch $match, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $match, $workspace)
            && $user->can('manage matches')
            && $this->canAccessListingBranch($user, $match);
    }

    /**
     * The match's branch is its listing's branch (a match has no branch_id
     * of its own); a detached listing is branch-less — denied for
     * restricted staff, never leaked.
     */
    private function canAccessListingBranch(User $user, PropertyMatch $match): bool
    {
        $branchId = (int) $match->listing()->value('branch_id');

        return app(BranchAccess::class)->canAccess($user, $branchId, (int) $match->workspace_id);
    }

    /**
     * Manage (contact, dismiss, hand-match): `manage matches`.
     */
    public function manage(User $user, PropertyMatch $match, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $match, $workspace)
            && $user->can('manage matches')
            && $this->canAccessListingBranch($user, $match);
    }

    /**
     * The assertBelongs backstop.
     */
    private function belongsToUserWorkspace(User $user, PropertyMatch $match, ?Workspace $workspace = null): bool
    {
        $workspace ??= app(WorkspaceContext::class)->current();

        return $workspace !== null && (int) $match->workspace_id === (int) $workspace->id;
    }
}
