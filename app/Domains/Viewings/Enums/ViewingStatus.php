<?php

declare(strict_types=1);

namespace App\Domains\Viewings\Enums;

/**
 * The viewing's ST-04 walk (§2.6.1 / workflows ST-04 — the docs' `requested`
 * state maps onto `scheduled` per §11). Repeats are separate rows; the
 * `rescheduled` status marks a moved appointment (confirm re-enters it).
 *
 * Legal transitions (authoritative for ViewingLifecycle):
 *   scheduled   → confirmed / completed / cancelled / no_show / rescheduled
 *   confirmed   → completed / cancelled / no_show / rescheduled
 *   rescheduled → confirmed / completed / cancelled / no_show / rescheduled
 *   completed / cancelled / no_show are terminal.
 */
enum ViewingStatus: string
{
    case Scheduled = 'scheduled';
    case Confirmed = 'confirmed';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case NoShow = 'no_show';
    case Rescheduled = 'rescheduled';

    /**
     * The viewing transition map: status → the statuses it may legally move to.
     *
     * @return array<string, list<string>>
     */
    public static function transitions(): array
    {
        return [
            self::Scheduled->value => [
                self::Confirmed->value,
                self::Completed->value,
                self::Cancelled->value,
                self::NoShow->value,
                self::Rescheduled->value,
            ],
            self::Confirmed->value => [
                self::Completed->value,
                self::Cancelled->value,
                self::NoShow->value,
                self::Rescheduled->value,
            ],
            self::Rescheduled->value => [
                self::Confirmed->value,
                self::Completed->value,
                self::Cancelled->value,
                self::NoShow->value,
                self::Rescheduled->value,
            ],
            self::Completed->value => [],
            self::Cancelled->value => [],
            self::NoShow->value => [],
        ];
    }
}
