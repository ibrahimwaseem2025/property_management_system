<?php

declare(strict_types=1);

namespace App\Domains\Branches\Services;

use App\Domains\Branches\Models\Branch;
use App\Domains\Users\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Spatie\Permission\PermissionRegistrar;

/**
 * UD-01 (approved 2026-12-19, decision D-1) — the GENERAL branch
 * authorization layer.
 *
 * Workspace isolation (the `BelongsToWorkspace` global scope) and branch
 * isolation are SEPARATE security boundaries. This service draws the branch
 * one: a staff member may only reach branch-owned records of the branches
 * they are assigned to (`branch_user` pivot), deny-by-default.
 *
 * Semantics (per the approved model, checklist H2.1):
 *  - platform super admins and the workspace's `Admin` role are unrestricted
 *    ("preserve unrestricted authorized administrator access");
 *  - unassigned and branch-less staff are DENIED (empty allow-list);
 *  - Owner/Client access is identity-based and NEVER routed through this
 *    layer — policies apply the branch gate only on their staff permission
 *    paths (the `$isOwn`/`viewOwn` paths bypass it);
 *  - everything is derived server-side; no frontend-supplied branch id is
 *    ever trusted (query scopes intersect with the allow-list);
 *  - existing domain-level checks (BR-76 payment recording, BR-77 ledger
 *    scopes, BR-81 maintenance derivation) keep their specialised rules —
 *    this layer is the shared backbone they already assume.
 *
 * `branchIdsFor` returns `null` for unrestricted users (no WHERE clause),
 * a list of branch ids otherwise (possibly empty = see nothing).
 */
final class BranchAccess
{
    /**
     * Whether the user bypasses branch restriction in the given workspace.
     * The role check runs under an EXPLICIT permissions-team context so the
     * service is correct outside request scope as well (middleware resets
     * the team after resolution; service callers may run pre- or
     * post-request).
     */
    public function isUnrestricted(User $user, ?int $workspaceId = null): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        $registrar = app(PermissionRegistrar::class);
        $previous = $registrar->getPermissionsTeamId();

        try {
            if ($workspaceId !== null) {
                $registrar->setPermissionsTeamId($workspaceId);
            }

            return $user->hasRole('Admin');
        } finally {
            $registrar->setPermissionsTeamId($previous);
        }
    }

    /**
     * The branch ids the user may reach inside a workspace; `null` when
     * unrestricted. Empty = deny-by-default (unassigned/branch-less staff).
     *
     * @return list<int>|null
     */
    public function branchIdsFor(User $user, int $workspaceId): ?array
    {
        if ($this->isUnrestricted($user, $workspaceId)) {
            return null;
        }

        return $user->branches()
            ->where('branches.workspace_id', $workspaceId)
            ->pluck('branches.id')
            ->all();
    }

    /**
     * The visible branch list for branch-aware staff interfaces (H2.2):
     * unrestricted users see every workspace branch, restricted staff only
     * their assignments.
     *
     * @return list<array{id: int, name: string}>
     */
    public function visibleBranches(User $user, int $workspaceId): array
    {
        $query = Branch::query()
            ->where('workspace_id', $workspaceId)
            ->orderBy('name');

        $ids = $this->branchIdsFor($user, $workspaceId);

        if ($ids !== null) {
            $query->whereKey($ids === [] ? [0] : $ids);
        }

        return $query->get(['id', 'name'])
            ->map(fn ($branch) => ['id' => (int) $branch->id, 'name' => (string) $branch->name])
            ->all();
    }

    /** Whether the user may reach a record on this branch (server-side truth). */
    public function canAccess(User $user, ?int $branchId, int $workspaceId): bool
    {
        $ids = $this->branchIdsFor($user, $workspaceId);

        if ($ids === null) {
            return true;
        }

        if ($branchId === null) {
            // A branch-less record is outside every assignment — denied for
            // restricted staff by default.
            return false;
        }

        return in_array($branchId, $ids, true);
    }

    /** @throws AuthorizationException */
    public function assertCanAccess(User $user, ?int $branchId, int $workspaceId): void
    {
        if ($this->canAccess($user, $branchId, $workspaceId)) {
            return;
        }

        throw new AuthorizationException(
            'This record belongs to a branch you are not assigned to.',
        );
    }

    /**
     * Scope a branch-owned query to the user's allow-list (staff index
     * reads). Unrestricted users get the query unchanged; restricted staff
     * only their branches' rows — including nothing when unassigned.
     */
    public function scopeVisibleTo(Builder $query, User $user, int $workspaceId): Builder
    {
        $ids = $this->branchIdsFor($user, $workspaceId);

        if ($ids === null) {
            return $query;
        }

        // An empty allow-list must match nothing (whereIn([]) => 0 = 1).
        return $query->whereIn($query->getModel()->getTable().'.branch_id', $ids);
    }
}
