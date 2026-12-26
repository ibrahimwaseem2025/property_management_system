<?php

declare(strict_types=1);

namespace App\Domains\Maintenance\Policies;

use App\Domains\Branches\Services\BranchAccess;
use App\Domains\Maintenance\Models\MaintenanceCost;
use App\Domains\Maintenance\Models\MaintenanceRequest;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Domains\Workspaces\Support\WorkspaceContext;

/**
 * The maintenance-cost policy: recording and approving ride
 * `record maintenance costs` (the operational lane); the four-eyes rule
 * itself (no self-approval) lives in MaintenanceLifecycle where the
 * transaction is. Portal parties see the request's costs through the
 * request policy, not through this one.
 *
 * UD-01: costs carry no branch of their own — the branch gate derives
 * from the parent request's branch (`maintenance_requests.branch_id`),
 * so restricted staff only reach costs of their assigned branches. The
 * parent branch is read with a direct keyed query (never a lazy-loaded
 * relation, which `Model::preventLazyLoading` forbids in a policy).
 */
class MaintenanceCostPolicy
{
    public function record(User $user, ?MaintenanceCost $cost = null, ?Workspace $workspace = null): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        if (! $user->can('record maintenance costs')) {
            return false;
        }

        if ($cost === null) {
            // Permission-only probe (no row yet — the store path); the
            // branch gate rides the parent request via recordOn().
            return $this->currentWorkspace() !== null;
        }

        return $this->sameWorkspace($cost, $workspace)
            && app(BranchAccess::class)->canAccess($user, $this->parentBranchId($cost), (int) $cost->workspace_id);
    }

    public function recordOn(User $user, MaintenanceRequest $request, ?Workspace $workspace = null): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        if (! $user->can('record maintenance costs')) {
            return false;
        }

        $workspace ??= $this->currentWorkspace();

        return $workspace !== null && (int) $workspace->id === (int) $request->workspace_id
            && app(BranchAccess::class)->canAccess($user, (int) $request->branch_id, (int) $request->workspace_id);
    }

    public function approve(User $user, ?MaintenanceCost $cost = null, ?Workspace $workspace = null): bool
    {
        return $this->record($user, $cost, $workspace);
    }

    private function parentBranchId(MaintenanceCost $cost): ?int
    {
        return MaintenanceRequest::query()
            ->whereKey($cost->maintenance_request_id)
            ->value('branch_id');
    }

    private function sameWorkspace(MaintenanceCost $cost, ?Workspace $workspace = null): bool
    {
        $workspace ??= $this->currentWorkspace();

        return $workspace !== null && (int) $workspace->id === (int) $cost->workspace_id;
    }

    private function currentWorkspace(): ?Workspace
    {
        return app(WorkspaceContext::class)->current();
    }
}
