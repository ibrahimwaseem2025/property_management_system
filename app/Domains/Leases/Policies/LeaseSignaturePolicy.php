<?php

declare(strict_types=1);

namespace App\Domains\Leases\Policies;

use App\Domains\Branches\Services\BranchAccess;
use App\Domains\Leases\Models\LeaseSignature;
use App\Domains\Leases\Policies\Concerns\ResolvesLeaseParty;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;

/**
 * LeaseSignaturePolicy — OWN LEASE, OWN SIGNATURE ROW ONLY. Staff read via
 * the lease permissions (the branch gate rides the staff path through the
 * lease's branch, UD-01); a party sees (and may sign) only their own role's
 * row of their own lease.
 */
class LeaseSignaturePolicy
{
    use ResolvesLeaseParty;

    /**
     * Staff (branch-gated): any signature of their assigned branches. A
     * party: their OWN row only (identity-based, no branch gate).
     */
    public function view(User $user, LeaseSignature $signature, ?Workspace $workspace = null): bool
    {
        if (! $this->leaseInUserWorkspace($user, $signature->lease, $workspace)) {
            return false;
        }

        $staffAllowed = ($user->can('view leases') || $user->can('manage leases'))
            && app(BranchAccess::class)->canAccess($user, $signature->lease->branch_id, $signature->lease->workspace_id);

        return $staffAllowed || $this->signatureBelongsToUser($user, $signature);
    }

    /**
     * The signing action: the row must be the ACTOR's own (own lease, own
     * signature row only) — the service re-asserts the party identity.
     * Identity-based only; no staff path, no branch gate.
     */
    public function sign(User $user, LeaseSignature $signature, ?Workspace $workspace = null): bool
    {
        if (! $this->leaseInUserWorkspace($user, $signature->lease, $workspace)) {
            return false;
        }

        return $this->signatureBelongsToUser($user, $signature);
    }

    private function signatureBelongsToUser(User $user, LeaseSignature $signature): bool
    {
        return (int) $signature->signer_user_id === (int) $user->id
            && $this->userIsLeaseParty($user, $signature->lease);
    }
}
