<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Http\Requests;

/**
 * ApproveApplicationRequest — POST /applications/{rentalApplication}/
 * approve (01 §D). The note is optional; the reservation walk is the
 * lifecycle's. No four-eyes gate exists in Acquisition (01 §E).
 */
class ApproveApplicationRequest extends AcquisitionFormRequest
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
            'note' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
