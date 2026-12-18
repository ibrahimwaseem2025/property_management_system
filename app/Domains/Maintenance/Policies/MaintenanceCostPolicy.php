<?php

declare(strict_types=1);

namespace App\Domains\Maintenance\Policies;

use App\Domains\Maintenance\Models\MaintenanceCost;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Support\WorkspaceContext;

/**
 * The maintenance-cost policy: recording and approving ride
 * `record maintenance costs` (the operational lane); the four-eyes rule
 * itself (no self-approval) lives in MaintenanceLifecycle where the
 * transaction is. Portal parties see the request's costs through the
 * request policy, not through this one.
 */
class MaintenanceCostPolicy
{
    public function record(User $user, ?MaintenanceCost $cost = null): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        if (! $user->can('record maintenance costs')) {
            return false;
        }

        if ($cost === null) {
            return false;
        }

        $workspace = app(WorkspaceContext::class)->current();

        return $workspace !== null && (int) $workspace->id === (int) $cost->workspace_id;
    }

    public function approve(User $user, ?MaintenanceCost $cost = null): bool
    {
        return $this->record($user, $cost);
    }
}
