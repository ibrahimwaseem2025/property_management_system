<?php

declare(strict_types=1);

namespace App\Domains\Leases\Policies;

use App\Domains\Leases\Models\Lease;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Domains\Workspaces\Support\WorkspaceContext;

/**
 * LeasePolicy — deny-by-default authorization for the lease surface.
 * Staff permissions are workspace-scoped by Spatie teams; the owner/client
 * self-service is identity-based (the parties of THEIR lease only) —
 * viewOwn/sign ride the workspace-scoped profiles, mirroring the R1/R2/R3/
 * R4 self-service pattern. Signing is per-ROLE: the owner may sign the
 * owner row, the client the client row — never each other's.
 *
 * [GATED UD-01] — branch-level authorization lands here when UD-01 is
 * approved; workspace-scoped only until then (R2-R4 lineage).
 */
class LeasePolicy
{
    /**
     * View a lease (staff surface): `view leases` (or manage) on the row's
     * own workspace.
     */
    public function view(User $user, Lease $lease, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $lease, $workspace)
            && ($user->can('view leases') || $user->can('manage leases'));
    }

    /**
     * Manage (draft, revise terms, cancel): `manage leases`.
     */
    public function manage(User $user, Lease $lease, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $lease, $workspace) && $user->can('manage leases');
    }

    /**
     * Approve (BR-52) / terminate (BR-58): `approve leases` — manager-level.
     */
    public function approve(User $user, Lease $lease, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $lease, $workspace) && $user->can('approve leases');
    }

    /**
     * The party's own read: the actor's workspace-scoped owner/client
     * profile must be the lease's principal pair. Soft-deleted profiles
     * lose the read (AD-07).
     */
    public function viewOwn(User $user, Lease $lease, ?Workspace $workspace = null): bool
    {
        if (! $this->belongsToUserWorkspace($user, $lease, $workspace)) {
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

    /**
     * Self-service signing: the actor must be a principal party of the
     * lease (the service then binds the row to the matching role).
     */
    public function sign(User $user, Lease $lease, ?Workspace $workspace = null): bool
    {
        return $this->viewOwn($user, $lease, $workspace);
    }

    /**
     * The assertBelongs backstop.
     */
    private function belongsToUserWorkspace(User $user, Lease $lease, ?Workspace $workspace = null): bool
    {
        $workspace ??= app(WorkspaceContext::class)->current();

        return $workspace !== null && (int) $lease->workspace_id === (int) $workspace->id;
    }
}
