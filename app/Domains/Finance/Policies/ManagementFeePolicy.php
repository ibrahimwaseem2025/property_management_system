<?php

declare(strict_types=1);

namespace App\Domains\Finance\Policies;

use App\Domains\Finance\Models\ManagementFee;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Domains\Workspaces\Support\WorkspaceContext;

/**
 * ManagementFeePolicy — staff-only (`manage fees` to calculate/void,
 * `view finance` to read). There is no external self-service on fees:
 * clients see derived balances, owners see payouts.
 */
class ManagementFeePolicy
{
    public function view(User $user, ManagementFee $fee, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $fee->workspace_id, $workspace)
            && ($user->can('view finance') || $user->can('manage fees'));
    }

    public function manage(User $user, ManagementFee $fee, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $fee->workspace_id, $workspace)
            && $user->can('manage fees');
    }

    private function belongsToUserWorkspace(User $user, int $rowWorkspaceId, ?Workspace $workspace = null): bool
    {
        $workspace ??= app(WorkspaceContext::class)->current();

        return $workspace !== null && (int) $rowWorkspaceId === (int) $workspace->id;
    }
}
