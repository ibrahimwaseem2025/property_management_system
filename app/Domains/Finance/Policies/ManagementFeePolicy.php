<?php

declare(strict_types=1);

namespace App\Domains\Finance\Policies;

use App\Domains\Branches\Services\BranchAccess;
use App\Domains\Finance\Models\ManagementFee;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Domains\Workspaces\Support\WorkspaceContext;

/**
 * ManagementFeePolicy — staff-only (`manage fees` to calculate/void,
 * `view finance` to read). There is no external self-service on fees:
 * clients see derived balances, owners see payouts.
 *
 * A fee carries no branch of its own — the staff branch gate (UD-01)
 * resolves through the lease's branch via BranchAccess.
 */
class ManagementFeePolicy
{
    public function view(User $user, ManagementFee $fee, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $fee->workspace_id, $workspace)
            && ($user->can('view finance') || $user->can('manage fees'))
            && app(BranchAccess::class)->canAccess($user, $this->branchIdFor($fee), $fee->workspace_id);
    }

    public function manage(User $user, ManagementFee $fee, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $fee->workspace_id, $workspace)
            && $user->can('manage fees')
            && app(BranchAccess::class)->canAccess($user, $this->branchIdFor($fee), $fee->workspace_id);
    }

    /**
     * The branch a fee belongs to is its lease's branch.
     */
    private function branchIdFor(ManagementFee $fee): ?int
    {
        return $fee->lease()->value('branch_id');
    }

    private function belongsToUserWorkspace(User $user, int $rowWorkspaceId, ?Workspace $workspace = null): bool
    {
        $workspace ??= app(WorkspaceContext::class)->current();

        return $workspace !== null && (int) $rowWorkspaceId === (int) $workspace->id;
    }
}
