<?php

declare(strict_types=1);

namespace App\Domains\Leases\Enums;

/**
 * The signature row's state (§2.7.5): placeholders start `pending` and
 * flip to signed / declined / voided — never deleted. Voiding is a status
 * write on a version bump (BR-55); the evidence columns survive it.
 */
enum LeaseSignatureStatus: string
{
    case Pending = 'pending';
    case Signed = 'signed';
    case Declined = 'declined';
    case Voided = 'voided';
}
