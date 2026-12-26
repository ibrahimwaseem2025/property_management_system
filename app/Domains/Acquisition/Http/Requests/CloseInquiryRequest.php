<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Http\Requests;

/**
 * CloseInquiryRequest — POST /inquiries/{clientInquiry}/close (01 §D).
 * The reason is mandatory; the lifecycle ALSO rejects an empty string
 * (double gate, friendly 422 both ways).
 */
class CloseInquiryRequest extends AcquisitionFormRequest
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
