<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Enums;

/**
 * The inquiry queue status (FINAL-INTEGRATED-SCHEMA §2.5.1): the walk is
 * new → assigned → in_progress → converted|closed. A portal lead may
 * convert straight into an application/viewing (the assignment steps are
 * the walk-in desk's discipline, not a hard requirement).
 *
 * Legal transitions (authoritative for InquiryLifecycle):
 *   new        → assigned / in_progress / converted / closed
 *   assigned   → in_progress / converted / closed
 *   in_progress → converted / closed / assigned (re-assignment)
 *   converted  is terminal (it produced an application or a viewing).
 *   closed     is terminal.
 */
enum InquiryStatus: string
{
    case New = 'new';
    case Assigned = 'assigned';
    case InProgress = 'in_progress';
    case Converted = 'converted';
    case Closed = 'closed';

    /**
     * The inquiry transition map: status → the statuses it may legally move to.
     *
     * @return array<string, list<string>>
     */
    public static function transitions(): array
    {
        return [
            self::New->value => [
                self::Assigned->value,
                self::InProgress->value,
                self::Converted->value,
                self::Closed->value,
            ],
            self::Assigned->value => [
                self::InProgress->value,
                self::Converted->value,
                self::Closed->value,
            ],
            self::InProgress->value => [
                self::Assigned->value,
                self::Converted->value,
                self::Closed->value,
            ],
            self::Converted->value => [],
            self::Closed->value => [],
        ];
    }
}
