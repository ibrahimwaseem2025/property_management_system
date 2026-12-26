<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Http\Requests;

/**
 * WithdrawApplicationRequest — POST /applications/{rentalApplication}/
 * withdraw (staff lane) and POST /my/applications/{rentalApplication}/
 * withdraw (client lane) (01 §D). The reason is optional on both paths
 * (BR-36); the reservation release is the lifecycle's.
 */
class WithdrawApplicationRequest extends AcquisitionFormRequest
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
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
