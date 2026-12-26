<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Http\Requests;

/**
 * RequestInformationRequest — POST /applications/{rentalApplication}/
 * request-information (01 §D). The note is mandatory (BR-22's
 * written-notes discipline); the lifecycle also rejects an empty string.
 */
class RequestInformationRequest extends AcquisitionFormRequest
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
            'note' => ['required', 'string', 'max:1000'],
        ];
    }
}
