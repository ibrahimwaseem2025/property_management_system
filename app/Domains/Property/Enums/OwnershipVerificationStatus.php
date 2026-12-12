<?php

declare(strict_types=1);

namespace App\Domains\Property\Enums;

/**
 * Ownership verification state for a property_ownerships row.
 */
enum OwnershipVerificationStatus: string
{
    case Unverified = 'unverified';
    case Verified = 'verified';
    case Rejected = 'rejected';
}
