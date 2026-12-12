<?php

declare(strict_types=1);

namespace App\Domains\Property\Enums;

/**
 * Furnishing level of a unit (the vocabulary shared by registrations,
 * units and the R4 matching criteria).
 */
enum UnitFurnishedStatus: string
{
    case Unfurnished = 'unfurnished';
    case SemiFurnished = 'semi_furnished';
    case Furnished = 'furnished';
}
