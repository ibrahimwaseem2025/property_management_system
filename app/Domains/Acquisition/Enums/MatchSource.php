<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Enums;

/**
 * Who produced a recommendation (§2.5.4): the matchmaker engine
 * (`matchmaker`, always attached to a run header) or a staff member
 * hand-matching a client to an offer (`staff`, no run required).
 */
enum MatchSource: string
{
    case Matchmaker = 'matchmaker';
    case Staff = 'staff';
}
