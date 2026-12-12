<?php

declare(strict_types=1);

namespace App\Domains\Property\Services;

/**
 * The result of a successful reference allocation: the raw counter value
 * and the composed, zero-padded human reference.
 */
final readonly class AllocatedReference
{
    public function __construct(
        public int $workspace_id,
        public string $type,
        public int $value,
        public string $reference,
    ) {}
}
