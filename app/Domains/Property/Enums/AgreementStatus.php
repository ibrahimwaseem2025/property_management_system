<?php

declare(strict_types=1);

namespace App\Domains\Property\Enums;

/**
 * Management agreement lifecycle (FINAL-INTEGRATED-SCHEMA §2.3.6).
 * `active` is the authoritative mandate the R7 fee calculator reads;
 * superseded agreements expire (kept for the fee history).
 */
enum AgreementStatus: string
{
    case Draft = 'draft';
    case Active = 'active';
    case Terminated = 'terminated';
    case Expired = 'expired';
}
