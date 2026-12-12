<?php

declare(strict_types=1);

namespace App\Domains\Property\Enums;

/**
 * The reference kinds the workspace_sequences infrastructure allocates.
 * Only `property` is consumed in R2; the rest are the vocabulary later
 * phases register counters for (one row per workspace per type).
 */
enum SequenceType: string
{
    case Property = 'property';
    case Listing = 'listing';
    case Inquiry = 'inquiry';
    case Application = 'application';
    case Viewing = 'viewing';
    case Lease = 'lease';
    case Payment = 'payment';
    case Deposit = 'deposit';
    case Payout = 'payout';
}
