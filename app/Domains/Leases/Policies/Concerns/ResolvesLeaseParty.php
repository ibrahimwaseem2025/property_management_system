<?php

declare(strict_types=1);

namespace App\Domains\Leases\Policies\Concerns;

use App\Domains\Leases\Models\Lease;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Domains\Workspaces\Support\WorkspaceContext;

/**
 * Shared lease-party resolution for the lease policies: the workspace
 * backstop plus the identity-based party check (the actor's workspace-
 * scoped owner/client profile must be the lease's principal pair).
 */
trait ResolvesLeaseParty
{
    protected function leaseInUserWorkspace(User $user, ?Lease $lease, ?Workspace $workspace = null): bool
    {
        if ($lease === null) {
            return false;
        }

        $workspace ??= app(WorkspaceContext::class)->current();

        return $workspace !== null && (int) $lease->workspace_id === (int) $workspace->id;
    }

    protected function userIsLeaseParty(User $user, ?Lease $lease): bool
    {
        if ($lease === null) {
            return false;
        }

        $ownerHolds = OwnerProfile::query()
            ->where('workspace_id', $lease->workspace_id)
            ->where('user_id', $user->id)
            ->whereKey($lease->owner_profile_id)
            ->exists();

        $clientHolds = ClientProfile::query()
            ->where('workspace_id', $lease->workspace_id)
            ->where('user_id', $user->id)
            ->whereKey($lease->client_profile_id)
            ->exists();

        return $ownerHolds || $clientHolds;
    }
}
