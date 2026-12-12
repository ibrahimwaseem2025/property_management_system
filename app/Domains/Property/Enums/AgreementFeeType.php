<?php

declare(strict_types=1);

namespace App\Domains\Property\Enums;

/**
 * The fee rule captured per management agreement (U5: there is NO universal
 * commission — percentage of collected rent, or a fixed monthly amount).
 */
enum AgreementFeeType: string
{
    case Percentage = 'percentage';
    case FixedAmount = 'fixed_amount';
}
