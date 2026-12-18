<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Enums;

/**
 * How an inquiry arrived (§2.5.1): portal leads carry a listing reference,
 * walk-ins/phone lines come through the front desk, `web` covers the site
 * form without a specific offer, `other` is the fallback bucket.
 */
enum InquirySource: string
{
    case Portal = 'portal';
    case Phone = 'phone';
    case WalkIn = 'walk_in';
    case Web = 'web';
    case Other = 'other';
}
