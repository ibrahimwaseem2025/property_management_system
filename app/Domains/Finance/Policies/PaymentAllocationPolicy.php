<?php

declare(strict_types=1);

namespace App\Domains\Finance\Policies;

use App\Domains\Branches\Services\BranchAccess;
use App\Domains\Finance\Models\PaymentAllocation;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Domains\Workspaces\Support\WorkspaceContext;

/**
 * PaymentAllocationPolicy — the allocation surface is staff-only
 * (`manage allocations`); the two-sided caps live in AllocationService.
 *
 * An allocation carries no branch of its own — the staff branch gate
 * (UD-01) resolves through the parent payment's branch via BranchAccess.
 */
class PaymentAllocationPolicy
{
    public function view(User $user, PaymentAllocation $allocation, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $allocation->workspace_id, $workspace)
            && ($user->can('view finance') || $user->can('manage allocations'))
            && app(BranchAccess::class)->canAccess($user, $this->branchIdFor($allocation), $allocation->workspace_id);
    }

    public function manage(User $user, PaymentAllocation $allocation, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $allocation->workspace_id, $workspace)
            && $user->can('manage allocations')
            && app(BranchAccess::class)->canAccess($user, $this->branchIdFor($allocation), $allocation->workspace_id);
    }

    /**
     * The branch an allocation belongs to is its payment's branch.
     */
    private function branchIdFor(PaymentAllocation $allocation): ?int
    {
        return $allocation->payment()->value('branch_id');
    }

    private function belongsToUserWorkspace(User $user, int $rowWorkspaceId, ?Workspace $workspace = null): bool
    {
        $workspace ??= app(WorkspaceContext::class)->current();

        return $workspace !== null && (int) $rowWorkspaceId === (int) $workspace->id;
    }
}
