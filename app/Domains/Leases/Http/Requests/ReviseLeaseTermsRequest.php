<?php

declare(strict_types=1);

namespace App\Domains\Leases\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /leases/{lease}/revise — the terms-revision payload (§D). All fields
 * nullable; at least one must be present. Term bounds (BR-53) and the BR-55
 * version bump / signature voiding are the service's rules.
 */
class ReviseLeaseTermsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'monthly_rent' => ['nullable', 'numeric', 'min:0', 'required_without_all:advance_amount,security_deposit_amount,duration_months,start_date'],
            'advance_amount' => ['nullable', 'numeric', 'min:0', 'required_without_all:monthly_rent,security_deposit_amount,duration_months,start_date'],
            'security_deposit_amount' => ['nullable', 'numeric', 'min:0', 'required_without_all:monthly_rent,advance_amount,duration_months,start_date'],
            'duration_months' => ['nullable', 'integer', 'min:1', 'required_without_all:monthly_rent,advance_amount,security_deposit_amount,start_date'],
            'start_date' => ['nullable', 'date', 'required_without_all:monthly_rent,advance_amount,security_deposit_amount,duration_months'],
        ];
    }
}
