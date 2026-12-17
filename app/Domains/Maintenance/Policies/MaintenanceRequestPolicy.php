<?php

declare(strict_types=1);

namespace App\Domains\Maintenance\Policies;

use App\Domains\Maintenance\Models\MaintenanceRequest;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Domains\Workspaces\Support\WorkspaceContext;

/**
 * The maintenance-module policy surface (Phase R8). The staff permission
 * vocabulary is `view maintenance` / `manage maintenance` (BR-76-style
 * matrix); the owner/client portal is identity-based self-service
 * (viewOwn — the reporter, the property's current owner, or the
 * active-lease client), never permission-based.
 */
class MaintenanceRequestPolicy
{
    /**
     * Staff read: a workspace member holding `view maintenance` (the
     * Receptionist included — the matrix's R). Super-admins pass.
     */
    public function view(User $user, ?MaintenanceRequest $request = null): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        if (! $user->can('view maintenance')) {
            return false;
        }

        if ($request === null) {
            return false;
        }

        return $this->sameWorkspace($user, (int) $request->workspace_id);
    }

    /**
     * The operational surface (triage/assign/update/close/costs): holds
     * `manage maintenance` on the request's workspace.
     */
    public function manage(User $user, ?MaintenanceRequest $request = null): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        if (! $user->can('manage maintenance')) {
            return false;
        }

        if ($request === null) {
            return false;
        }

        return $this->sameWorkspace($user, (int) $request->workspace_id);
    }

    /**
     * Identity-based portal read (BR-80): the reporter, a current owner
     * of the property, or the active-lease client. No permission and no
     * membership involved — the identity anchors through the request's
     * own workspace rows. The request's portal flags + the BR-82 update
     * visibility still gate WHAT the payload carries.
     */
    public function viewOwn(User $user, ?MaintenanceRequest $request = null): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        if ($request === null) {
            return false;
        }

        return $request->isPortalParty($user);
    }

    private function sameWorkspace(User $user, int $workspaceId): bool
    {
        $workspace = app(WorkspaceContext::class)->current();

        if ($workspace !== null) {
            return (int) $workspace->id === $workspaceId;
        }

        return $user->workspaces()->whereKey($workspaceId)->exists();
    }
}
