<?php

declare(strict_types=1);

namespace App\Domains\Finance\Policies;

use App\Domains\Finance\Models\SecurityDeposit;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Domains\Workspaces\Support\WorkspaceContext;

/**
 * SecurityDepositPolicy — staff access via `manage deposits`; the client
 * sees their OWN deposit (a liability to them, BR-74); the refund walk
 * is gated on `approve payouts` (Branch Manager, BR-74) at the service
 * AND here.
 */
class SecurityDepositPolicy
{
    public function view(User $user, SecurityDeposit $deposit, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $deposit->workspace_id, $workspace)
            && ($user->can('view finance') || $user->can('manage deposits'));
    }

    public function manage(User $user, SecurityDeposit $deposit, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $deposit->workspace_id, $workspace)
            && $user->can('manage deposits');
    }

    /**
     * BR-74 — the Branch Manager approval gate for refunds.
     */
    public function approvePayout(User $user, SecurityDeposit $deposit, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $deposit->workspace_id, $workspace)
            && $user->can('approve payouts');
    }

    /**
     * The client's own read: the deposit is THEIR lease's liability.
     */
    public function viewOwn(User $user, SecurityDeposit $deposit, ?Workspace $workspace = null): bool
    {
        if (! $this->belongsToUserWorkspace($user, $deposit->workspace_id, $workspace)) {
            return false;
        }

        return ClientProfile::query()
            ->where('workspace_id', $deposit->workspace_id)
            ->where('user_id', $user->id)
            ->whereKey($deposit->lease->client_profile_id)
            ->exists();
    }

    private function belongsToUserWorkspace(User $user, int $rowWorkspaceId, ?Workspace $workspace = null): bool
    {
        $workspace ??= app(WorkspaceContext::class)->current();

        return $workspace !== null && (int) $rowWorkspaceId === (int) $workspace->id;
    }
}
