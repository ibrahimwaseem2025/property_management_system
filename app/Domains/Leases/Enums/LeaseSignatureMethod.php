<?php

declare(strict_types=1);

namespace App\Domains\Leases\Enums;

/**
 * How the party signed (§2.7.5): a typed legal name or a drawn signature
 * image (stored through the kit file system). UD-09: simple e-signature
 * with an audit trail — not an accredited trust-service signature.
 */
enum LeaseSignatureMethod: string
{
    case TypedName = 'typed_name';
    case Drawn = 'drawn';
}
