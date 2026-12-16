<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Enums;

/**
 * What triggered a matching run (§2.5.3): a staff member pressing the
 * button, a listing going live, or the scheduled sweeper. The
 * `listing_published` trigger is wired by the portal/dashboard phase — the
 * job and the service accept it from R4 on (vocabulary-complete).
 */
enum MatchRunTrigger: string
{
    case Manual = 'manual';
    case ListingPublished = 'listing_published';
    case Scheduled = 'scheduled';
}
