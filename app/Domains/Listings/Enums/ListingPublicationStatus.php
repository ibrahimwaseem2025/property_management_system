<?php

declare(strict_types=1);

namespace App\Domains\Listings\Enums;

/**
 * The publication axis of a listing (FINAL-INTEGRATED-SCHEMA §2.4.1) —
 * the offer's client-visibility lifecycle, deliberately separate from the
 * unit's condition and the availability axis. Only `published` listings
 * reach search, and only when they are also `available`.
 *
 * Legal transitions (authoritative for ListingLifecycle):
 *   draft            → published (staff publish, gate checked) / pending_approval / withdrawn
 *   pending_approval → published (gate checked) / withdrawn
 *   published        → suspended / expired (scheduled) / withdrawn
 *   suspended        → published (gate re-checked) / expired / withdrawn
 *   expired          → published (gate re-checked) / withdrawn
 *   withdrawn        is terminal (history intact; a new offer needs a new listing).
 *
 * `pending_approval` is vocabulary-complete for a future owner-facing
 * "request publication" flow; nothing in R3 writes it (recorded deviation
 * R3-D5) — the transition map is ready so that flow needs no schema surgery.
 */
enum ListingPublicationStatus: string
{
    case Draft = 'draft';
    case PendingApproval = 'pending_approval';
    case Published = 'published';
    case Suspended = 'suspended';
    case Withdrawn = 'withdrawn';
    case Expired = 'expired';

    /**
     * The listing transition map: status → the statuses it may legally move to.
     *
     * @return array<string, list<string>>
     */
    public static function transitions(): array
    {
        return [
            self::Draft->value => [
                self::PendingApproval->value,
                self::Published->value,
                self::Withdrawn->value,
            ],
            self::PendingApproval->value => [self::Published->value, self::Withdrawn->value],
            self::Published->value => [
                self::Suspended->value,
                self::Expired->value,
                self::Withdrawn->value,
            ],
            self::Suspended->value => [
                self::Published->value,
                self::Expired->value,
                self::Withdrawn->value,
            ],
            self::Expired->value => [self::Published->value, self::Withdrawn->value],
            self::Withdrawn->value => [],
        ];
    }
}
