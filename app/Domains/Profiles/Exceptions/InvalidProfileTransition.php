<?php

declare(strict_types=1);

namespace App\Domains\Profiles\Exceptions;

use RuntimeException;

/**
 * Raised by ProfileLifecycle when a status transition is not allowed — the
 * controller surface renders it as a 422 (the working agreement: illegal
 * transition → domain exception → 422).
 */
final class InvalidProfileTransition extends RuntimeException
{
    public static function from(object $profile, string $to): self
    {
        $from = is_object($profile->status) && property_exists($profile->status, 'value')
            ? $profile->status->value
            : (string) $profile->status;

        return new self(
            sprintf('A %s profile cannot transition from "%s" to "%s".', class_basename($profile), $from, $to),
        );
    }
}
