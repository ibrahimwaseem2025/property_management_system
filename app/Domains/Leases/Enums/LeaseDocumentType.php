<?php

declare(strict_types=1);

namespace App\Domains\Leases\Enums;

/**
 * The contractual record types (§2.7.4). `contract` is the generated
 * agreement itself; `annexure` is the vocabulary-complete slot for
 * attachments generated in a later phase.
 */
enum LeaseDocumentType: string
{
    case Contract = 'contract';
    case Annexure = 'annexure';
}
