<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Policies;

use App\Domains\Acquisition\Models\RentalApplication;
use App\Domains\Branches\Services\BranchAccess;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Domains\Workspaces\Support\WorkspaceContext;

/**
 * RentalApplicationPolicy — deny-by-default authorization for the
 * application pipeline. Staff review rides `manage applications` /
 * `view applications`? — the approved matrix has ONE manage permission and
 * no separate view: viewing is part of managing (`manage applications`
 * covers the queue read; Receptionist holds neither). The applicant's own
 * read (and later withdrawal from the portal) is identity-based via the
 * workspace-scoped client profile — the R1/R2/R3 self-service pattern.
 *
 * UD-01 — the branch gate rides the STAFF permission paths only (the
 * application snapshots its listing's branch); `viewOwn`/`withdrawOwn`
 * below stay identity-based and are NEVER routed through BranchAccess.
 */
class RentalApplicationPolicy
{
    /**
     * View an application (staff surface): `manage applications` on the
     * row's own workspace.
     */
    public function view(User $user, RentalApplication $application, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $application, $workspace)
            && $user->can('manage applications')
            && app(BranchAccess::class)->canAccess($user, $application->branch_id, (int) $application->workspace_id);
    }

    /**
     * Manage (review, approve, reject, staff withdrawal): `manage applications`.
     */
    public function manage(User $user, RentalApplication $application, ?Workspace $workspace = null): bool
    {
        return $this->belongsToUserWorkspace($user, $application, $workspace)
            && $user->can('manage applications')
            && app(BranchAccess::class)->canAccess($user, $application->branch_id, (int) $application->workspace_id);
    }

    /**
     * The applicant's own read (identity-based): the actor's workspace-
     * scoped client profile must be the application's client. A soft-deleted
     * profile loses the read (AD-07).
     */
    public function viewOwn(User $user, RentalApplication $application, ?Workspace $workspace = null): bool
    {
        if (! $this->belongsToUserWorkspace($user, $application, $workspace)) {
            return false;
        }

        return ClientProfile::query()
            ->where('workspace_id', $application->workspace_id)
            ->where('user_id', $user->id)
            ->whereKey($application->client_profile_id)
            ->exists();
    }

    /**
     * The applicant's own withdrawal (BR-36) — same identity gate as the
     * self-read; the lifecycle refuses it beyond the converted boundary.
     */
    public function withdrawOwn(User $user, RentalApplication $application, ?Workspace $workspace = null): bool
    {
        return $this->viewOwn($user, $application, $workspace);
    }

    /**
     * The assertBelongs backstop.
     */
    private function belongsToUserWorkspace(User $user, RentalApplication $application, ?Workspace $workspace = null): bool
    {
        $workspace ??= app(WorkspaceContext::class)->current();

        return $workspace !== null && (int) $application->workspace_id === (int) $workspace->id;
    }
}
