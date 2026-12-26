<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Http\Requests;

/**
 * RejectApplicationRequest — POST /applications/{rentalApplication}/
 * reject (01 §D). The reason is mandatory and becomes the applicant-
 * visible decision_reason.
 */
class RejectApplicationRequest extends AcquisitionFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}
