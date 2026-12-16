<?php

declare(strict_types=1);

namespace App\Domains\Viewings\Enums;

/**
 * The staff's read of the client's mood during a viewing (§2.6.3) — a
 * coarse, non-identifying signal the owner-facing aggregates may count.
 */
enum ViewingSentiment: string
{
    case Positive = 'positive';
    case Neutral = 'neutral';
    case Negative = 'negative';
}
