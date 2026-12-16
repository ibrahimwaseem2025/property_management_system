<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Enums;

/**
 * The rental application's ST-03 walk (§2.5.5 / workflows ST-03): the
 * review lane runs submitted → under_review → approved|rejected with the
 * information loop; withdrawal is allowed while open (BR-36);
 * converted_to_lease is written ONLY by the lease service in R6.
 *
 * The blueprint's `not_selected` maps to `rejected` with a reason (§11):
 * when a lease activates, the remaining open applications on the unit
 * become `rejected` with the not-selected note (BR-35, R6 writer).
 *
 * `draft` is vocabulary-complete for a future portal save-draft flow;
 * nothing in R4 writes it (the R3-D5 precedent) — submitted_at is NOT NULL
 * per §2.5.5, so a persisted draft would need its own writer first.
 *
 * Legal transitions (authoritative for ApplicationLifecycle):
 *   submitted → under_review / withdrawn
 *   under_review → additional_information_required / approved / rejected / withdrawn
 *   additional_information_required → under_review / withdrawn
 *   approved → withdrawn (until the lease walk starts; R6 conversion only)
 *   rejected / withdrawn / converted_to_lease are terminal.
 */
enum ApplicationStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case UnderReview = 'under_review';
    case AdditionalInformationRequired = 'additional_information_required';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Withdrawn = 'withdrawn';
    case ConvertedToLease = 'converted_to_lease';

    /** The statuses that hold a "slot" for BR-32/BR-33 accounting. */
    public static function open(): array
    {
        return [
            self::Submitted->value,
            self::UnderReview->value,
            self::AdditionalInformationRequired->value,
            self::Approved->value,
        ];
    }

    /**
     * The application transition map: status → the statuses it may legally move to.
     *
     * @return array<string, list<string>>
     */
    public static function transitions(): array
    {
        return [
            self::Draft->value => [self::Submitted->value],
            self::Submitted->value => [self::UnderReview->value, self::Withdrawn->value],
            self::UnderReview->value => [
                self::AdditionalInformationRequired->value,
                self::Approved->value,
                self::Rejected->value,
                self::Withdrawn->value,
            ],
            self::AdditionalInformationRequired->value => [
                self::UnderReview->value,
                self::Withdrawn->value,
            ],
            self::Approved->value => [self::Withdrawn->value],
            self::Rejected->value => [],
            self::Withdrawn->value => [],
            // converted_to_lease is reached only through the lease service's
            // direct stamp (R6) — never through this transition map.
            self::ConvertedToLease->value => [],
        ];
    }
}
