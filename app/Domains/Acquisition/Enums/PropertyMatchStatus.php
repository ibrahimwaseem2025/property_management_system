<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Enums;

/**
 * The recommendation's follow-up status (§2.5.4): suggested → contacted →
 * dismissed, or dismissed directly. `converted` is NEVER written by the
 * application or matching flow — only the lease service (R6) stamps it
 * when the lease activates (structurally: excluded from fillable, exposed
 * by no acquisition lifecycle method).
 */
enum PropertyMatchStatus: string
{
    case Suggested = 'suggested';
    case Contacted = 'contacted';
    case Dismissed = 'dismissed';
    case Converted = 'converted';
}
