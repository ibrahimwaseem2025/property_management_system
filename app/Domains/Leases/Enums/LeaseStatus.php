<?php

declare(strict_types=1);

namespace App\Domains\Leases\Enums;

/**
 * The lease's ST-05 walk (§2.7.1 / workflows ST-05; §11 vocabulary). The
 * blueprint's `pending_approval` state maps onto the draft row's
 * approved_by/at columns (BR-52) — approval is a column stamp while the
 * status stays `draft`; `awaiting_signatures` is the first MOVED status
 * (the terms freeze, BR-55).
 *
 * Legal transitions (authoritative for LeaseLifecycle):
 *   draft            → awaiting_signatures (manager-approved; freeze) / cancelled
 *   awaiting_signatures → draft (terms revised — version up) / active? NO —
 *                        activation requires BOTH signatures (BR-56) and
 *                        runs from partially_signed / awaiting_signatures
 *                        (a placeholder row may be declined meanwhile)
 *                      → cancelled
 *   partially_signed → draft (terms revised) / active (both signed) / cancelled
 *   active           → expired (scheduled, end date passed) / terminated (BR-58)
 *   expiring         → expired (vocabulary-complete; the near-end marker is
 *                       written by the reminder scheduler, R8)
 *   expired / terminated / cancelled are terminal.
 */
enum LeaseStatus: string
{
    case Draft = 'draft';
    case AwaitingSignatures = 'awaiting_signatures';
    case PartiallySigned = 'partially_signed';
    case Active = 'active';
    case Expiring = 'expiring';
    case Expired = 'expired';
    case Terminated = 'terminated';
    case Cancelled = 'cancelled';

    /** The statuses that occupy the unit (BR-54's live set). */
    public static function live(): array
    {
        return [
            self::AwaitingSignatures->value,
            self::PartiallySigned->value,
            self::Active->value,
        ];
    }

    /**
     * The lease transition map: status → the statuses it may legally move to.
     *
     * @return array<string, list<string>>
     */
    public static function transitions(): array
    {
        return [
            self::Draft->value => [self::AwaitingSignatures->value, self::Cancelled->value],
            self::AwaitingSignatures->value => [self::Draft->value, self::PartiallySigned->value, self::Cancelled->value],
            self::PartiallySigned->value => [self::Draft->value, self::Active->value, self::Cancelled->value],
            self::Active->value => [self::Expired->value, self::Terminated->value, self::Expiring->value],
            self::Expiring->value => [self::Expired->value, self::Terminated->value],
            self::Expired->value => [],
            self::Terminated->value => [],
            self::Cancelled->value => [],
        ];
    }
}
