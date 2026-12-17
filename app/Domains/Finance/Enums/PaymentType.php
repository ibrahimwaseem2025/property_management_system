<?php

declare(strict_types=1);

namespace App\Domains\Finance\Enums;

/**
 * The cash-ledger row kind (ADR-009 option B): amounts are ALWAYS
 * positive; the type carries the direction. A mistake is fixed by a
 * `reversal` row against the original (BR-71, NFR-D01) — never by edit
 * or delete.
 */
enum PaymentType: string
{
    case Payment = 'payment';
    case Reversal = 'reversal';
    case Refund = 'refund';
}
