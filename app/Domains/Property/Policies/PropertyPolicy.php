<?php

declare(strict_types=1);

namespace App\Domains\Property\Policies;

use App\Domains\Property\Models\Property;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Domains\Workspaces\Support\WorkspaceContext;

/**
 * PropertyPolicy — deny-by-default authorization for the approved-property
 * surface. Permission checks are workspace-scoped by Spatie teams (the
 * permission resolves against the ACTIVE workspace's team), and the
 * workspace column check (assertBelongs → 404 pattern) is the isolation
 * backstop: a foreign workspace's row is invisible — denied, never leaked.
 *
 * The workspace comes from the caller (the controller's resolved tenant) or
 * the WorkspaceContext fallback, mirroring the R1 controller 404 pattern.
 *
 * [GATED UD-01] — branch-level authorization (BranchAccess::branchIdsFor +
 * a visibleTo scope) lands here when UD-01 is approved; until then the
 * module is workspace-scoped only, per the roadmap's recorded fallback.
 */
class PropertyPolicy
{
    /**
     * View a property: `view properties` (or manage) on the row's own
     * workspace.
     */
    public function view(User $user, Property $property, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $property, $workspace)
            && ($user->can('view properties') || $user->can('manage properties'));
    }

    /**
     * Manage (edit details, units, media, status): `manage properties`.
     */
    public function manage(User $user, Property $property, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $property, $workspace) && $user->can('manage properties');
    }

    /**
     * Verification-adjacent actions: `verify properties`.
     */
    public function verify(User $user, Property $property, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $property, $workspace) && $user->can('verify properties');
    }

    /**
     * The assertBelongs backstop: the row must belong to the workspace the
     * actor's permissions currently resolve against.
     */
    private function belongsToUserWorkspace(User $user, Property $property, ?Workspace $workspace = null): bool
    {
        $workspace ??= app(WorkspaceContext::class)->current();

        return $workspace !== null && (int) $property->workspace_id === (int) $workspace->id;
    }
}
