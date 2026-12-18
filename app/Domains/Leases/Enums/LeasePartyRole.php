<?php

declare(strict_types=1);

namespace App\Domains\Leases\Enums;

/**
 * The additional party roles on a lease (§2.7.3): the principal pair
 * (owner + client) lives on the lease row itself; lease_parties records
 * everyone else — co-tenants on the client side, co-owners on the owner
 * side, and guarantors (always client-side in practice; the profile link
 * decides the side, not the role).
 */
enum LeasePartyRole: string
{
    case CoTenant = 'co_tenant';
    case Guarantor = 'guarantor';
    case CoOwner = 'co_owner';
}
