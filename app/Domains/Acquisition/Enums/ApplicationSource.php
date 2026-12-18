<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Enums;

/**
 * How an application was raised (§2.5.5): through the client portal, from
 * a specialist's match recommendation, or logged by the front desk for a
 * walk-in.
 */
enum ApplicationSource: string
{
    case ClientPortal = 'client_portal';
    case StaffMatch = 'staff_match';
    case WalkIn = 'walk_in';
}
