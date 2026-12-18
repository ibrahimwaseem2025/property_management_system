<?php

declare(strict_types=1);

namespace App\Domains\Leases\Policies;

use App\Domains\Leases\Models\LeaseSignature;
use App\Domains\Leases\Policies\Concerns\ResolvesLeaseParty;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;

/**
 * LeaseSignaturePolicy — OWN LEASE, OWN SIGNATURE ROW ONLY. Staff read via
 * the lease permissions; a party sees (and may sign) only their own role's
 * row of their own lease.
 */
class LeaseSignaturePolicy
{
    use ResolvesLeaseParty;

    /**
     * Staff: any signature of their workspace. A party: their OWN row only.
     */
    public function view(User $user, LeaseSignature $signature, ?Workspace $workspace = null): bool
    {
        if (! $this->leaseInUserWorkspace($user, $signature->lease, $workspace)) {
            return false;
        }

        if ($user->can('view leases') || $user->can('manage leases')) {
            return true;
        }

        return $this->signatureBelongsToUser($user, $signature);
    }

    /**
     * The signing action: the row must be the ACTOR's own (own lease, own
     * signature row only) — the service re-asserts the party identity.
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
