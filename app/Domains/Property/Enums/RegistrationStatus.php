<?php

declare(strict_types=1);

namespace App\Domains\Property\Enums;

/**
 * Registration lifecycle (ST-01, approved final model): the status walk of
 * a submission — a submission is never directly a rentable record; only
 * approval converts it (transactionally) into property + unit + ownership.
 *
 * Legal transitions (authoritative for PropertyLifecycle):
 *   draft → submitted (owner submits; BR-14) / withdrawn
 *   submitted → under_review (specialist takes it) / withdrawn
 *   under_review → approved | rejected (reason required) | changes_requested | withdrawn
 *   changes_requested → submitted (owner resubmits; BR-14 re-checked) / withdrawn
 *   approved / rejected / withdrawn are terminal.
 */
enum RegistrationStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case UnderReview = 'under_review';
    case ChangesRequested = 'changes_requested';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Withdrawn = 'withdrawn';

    /**
     * The ST-01 transition map: status → the statuses it may legally move to.
     *
     * @return array<string, list<string>>
     */
    public static function transitions(): array
    {
        return [
            self::Draft->value => [self::Submitted->value, self::Withdrawn->value],
            self::Submitted->value => [self::UnderReview->value, self::Withdrawn->value],
            self::UnderReview->value => [
                self::Approved->value,
                self::Rejected->value,
                self::ChangesRequested->value,
                self::Withdrawn->value,
            ],
            self::ChangesRequested->value => [self::Submitted->value, self::Withdrawn->value],
            self::Approved->value => [],
            self::Rejected->value => [],
            self::Withdrawn->value => [],
        ];
    }

    /**
     * The owner can act (submit / resubmit / withdraw) in these states.
     *
     * @return list<string>
     */
    public static function ownerMutable(): array
    {
        return [
            self::Draft->value,
            self::Submitted->value,
            self::UnderReview->value,
            self::ChangesRequested->value,
        ];
    }
}
