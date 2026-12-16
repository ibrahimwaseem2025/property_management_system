<?php

declare(strict_types=1);

namespace App\Domains\Leases\Exceptions;

use RuntimeException;

/**
 * A lease was asked to move outside its approved ST-05 map, to activate
 * without both signatures (BR-56), or to send for signatures without the
 * manager approval (BR-52). Controllers map this to a friendly 422; the
 * service boundary fails loudly here.
 */
class InvalidLeaseTransition extends RuntimeException
{
    public static function because(string $message): self
    {
        return new self($message);
    }
}
