<?php

declare(strict_types=1);

namespace App\Domains\Listings\Policies;

use App\Domains\Branches\Services\BranchAccess;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Domains\Workspaces\Support\WorkspaceContext;

/**
 * ListingPolicy — deny-by-default authorization for the listing surface.
 * Permission checks are workspace-scoped by Spatie teams (the permission
 * resolves against the ACTIVE workspace's team), and the workspace column
 * check (assertBelongs → 404 pattern) is the isolation backstop: a foreign
 * workspace's row is invisible — denied, never leaked.
 *
 * The workspace comes from the caller (the controller's resolved tenant) or
 * the WorkspaceContext fallback, mirroring the R2 controller 404 pattern.
 *
 * Owner-facing read (`viewOwn`) is identity-based — the actor's workspace-
 * scoped owner profile owns the listing (same pattern as R1 profile
 * self-service and R2 registration self-service; no listings permission
 * involved). Portal search of OTHER owners' published offers rides the
 * public searchable surface, not this policy.
 *
 * [GATED UD-01] — branch-level authorization (BranchAccess::branchIdsFor +
 * a visibleTo scope) lands here when UD-01 is approved; until then the
 * module is workspace-scoped only, per the roadmap's recorded fallback.
 */
class ListingPolicy
{
    /**
     * View a listing (staff surface): `view listings` (or manage) on the
     * row's own workspace.
     */
    public function view(User $user, PropertyListing $listing, ?Workspace $workspace = null): bool
    {
        // UD-01: the branch gate rides the STAFF permission path only — the
        // owner's viewOwn below is identity-based and unaffected.
        return $this->belongsToUserWorkspace($user, $listing, $workspace)
            && ($user->can('view listings') || $user->can('manage listings'))
            && app(BranchAccess::class)->canAccess($user, $listing->branch_id, $listing->workspace_id);
    }

    /**
     * Manage (edit details, draft maintenance): `manage listings`.
     */
    public function manage(User $user, PropertyListing $listing, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $listing, $workspace)
            && $user->can('manage listings')
            && app(BranchAccess::class)->canAccess($user, $listing->branch_id, $listing->workspace_id);
    }

    /**
     * Publication actions (publish / suspend / expire): `publish listings`.
     */
    public function publish(User $user, PropertyListing $listing, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $listing, $workspace)
            && $user->can('publish listings')
            && app(BranchAccess::class)->canAccess($user, $listing->branch_id, $listing->workspace_id);
    }

    /**
     * The owner's read of their OWN offer: the actor's workspace-scoped
     * owner profile must be the listing's owner (identity-based; a
     * soft-deleted profile loses the read, AD-07).
     */
    public function viewOwn(User $user, PropertyListing $listing, ?Workspace $workspace = null): bool
    {
        if (! $this->belongsToUserWorkspace($user, $listing, $workspace)) {
            return false;
        }

        return OwnerProfile::query()
            ->where('workspace_id', $listing->workspace_id)
            ->where('user_id', $user->id)
            ->whereKey($listing->owner_profile_id)
            ->exists();
    }

    /**
     * The assertBelongs backstop: the row must belong to the workspace the
     * actor's permissions currently resolve against.
     */
    private function belongsToUserWorkspace(User $user, PropertyListing $listing, ?Workspace $workspace = null): bool
    {
        $workspace ??= app(WorkspaceContext::class)->current();

        return $workspace !== null && (int) $listing->workspace_id === (int) $workspace->id;
    }
}
