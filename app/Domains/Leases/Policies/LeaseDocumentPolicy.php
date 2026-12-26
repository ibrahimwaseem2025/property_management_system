<?php

declare(strict_types=1);

namespace App\Domains\Leases\Policies;

use App\Domains\Branches\Services\BranchAccess;
use App\Domains\Leases\Models\LeaseDocument;
use App\Domains\Leases\Policies\Concerns\ResolvesLeaseParty;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;

/**
 * LeaseDocumentPolicy — staff read via `view leases`/`manage leases` (the
 * branch gate rides the staff path through the lease's branch, UD-01); the
 * lease's principal parties read their own contractual records.
 */
class LeaseDocumentPolicy
{
    use ResolvesLeaseParty;

    public function view(User $user, LeaseDocument $document, ?Workspace $workspace = null): bool
    {
        if (! $this->documentInUserWorkspace($user, $document, $workspace)) {
            return false;
        }

        $lease = $document->lease;

        $staffAllowed = ($user->can('view leases') || $user->can('manage leases'))
            && app(BranchAccess::class)->canAccess($user, $lease->branch_id, $lease->workspace_id);

        return $staffAllowed || $this->userIsLeaseParty($user, $lease);
    }

    public function manage(User $user, LeaseDocument $document, ?Workspace $workspace = null): bool
    {
        if (! $this->documentInUserWorkspace($user, $document, $workspace)) {
            return false;
        }

        $lease = $document->lease;

        return $user->can('manage leases')
            && app(BranchAccess::class)->canAccess($user, $lease->branch_id, $lease->workspace_id);
    }

    /**
     * The document download: the document grant above (staff-with-branch or
     * lease party) is the row-level authorization; the file itself must
     * exist. Streaming goes through the document's FileItem media (never a
     * raw storage path). FileItemPolicy::download is consulted where it can
     * apply, but it cannot be a hard requirement: the HasFiles default
     * (`canViewFiles` → super admin / `manage all files`) would deny the
     * documented lease-party access, whose grant rides this policy.
     */
    public function download(User $user, LeaseDocument $document, ?Workspace $workspace = null): bool
    {
        return $this->view($user, $document, $workspace)
            && $document->fileItem()->exists();
    }

    private function documentInUserWorkspace(User $user, LeaseDocument $document, ?Workspace $workspace = null): bool
    {
        return $this->leaseInUserWorkspace($user, $document->lease, $workspace);
    }
}
