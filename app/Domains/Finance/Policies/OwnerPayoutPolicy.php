<?php

declare(strict_types=1);

namespace App\Domains\Finance\Policies;

use App\Domains\Branches\Services\BranchAccess;
use App\Domains\Finance\Models\OwnerPayout;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Domains\Workspaces\Support\WorkspaceContext;

/**
 * OwnerPayoutPolicy — staff access is workspace+branch scoped
 * (`view finance` reads, `approve payouts` drives the approval/paid
 * walk; the staff branch gate is BranchAccess on the payout's own
 * `branch_id`, UD-01/C12); the OWNER's read is identity-based and the
 * payload they receive is the anonymised OwnerStatementPayload
 * (BR-77, ADR-011).
 *
 * `markPaid`/`void`/statement generation have no dedicated policy
 * actions — they map to `approve` (manager money-out actions) and
 * `view` (statement read) respectively.
 */
class OwnerPayoutPolicy
{
    public function view(User $user, OwnerPayout $payout, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $payout->workspace_id, $workspace)
            && ($user->can('view finance') || $user->can('approve payouts'))
            && app(BranchAccess::class)->canAccess($user, $payout->branch_id, $payout->workspace_id);
    }

    public function approve(User $user, OwnerPayout $payout, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $payout->workspace_id, $workspace)
            && $user->can('approve payouts')
            && app(BranchAccess::class)->canAccess($user, $payout->branch_id, $payout->workspace_id);
    }

    /**
     * The owner's own read: the payout belongs to THEIR owner profile.
     */
    public function viewOwn(User $user, OwnerPayout $payout, ?Workspace $workspace = null): bool
    {
        if (! $this->belongsToUserWorkspace($user, $payout->workspace_id, $workspace)) {
            return false;
        }

        return OwnerProfile::query()
            ->where('workspace_id', $payout->workspace_id)
            ->where('user_id', $user->id)
            ->whereKey($payout->owner_profile_id)
            ->exists();
    }

    private function belongsToUserWorkspace(User $user, int $rowWorkspaceId, ?Workspace $workspace = null): bool
    {
        $workspace ??= app(WorkspaceContext::class)->current();

        return $workspace !== null && (int) $rowWorkspaceId === (int) $workspace->id;
    }
}
