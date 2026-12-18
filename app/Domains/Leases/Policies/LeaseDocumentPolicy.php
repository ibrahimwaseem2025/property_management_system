<?php

declare(strict_types=1);

namespace App\Domains\Leases\Policies;

use App\Domains\Leases\Models\LeaseDocument;
use App\Domains\Leases\Policies\Concerns\ResolvesLeaseParty;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;

/**
 * LeaseDocumentPolicy — staff read via `view leases`/`manage leases`; the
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

        return $user->can('view leases') || $user->can('manage leases')
            || $this->userIsLeaseParty($user, $document->lease);
    }

    public function manage(User $user, LeaseDocument $document, ?Workspace $workspace = null): bool
    {
        return $this->documentInUserWorkspace($user, $document, $workspace) && $user->can('manage leases');
    }

    private function documentInUserWorkspace(User $user, LeaseDocument $document, ?Workspace $workspace = null): bool
    {
        return $this->leaseInUserWorkspace($user, $document->lease, $workspace);
    }
}
