<?php

declare(strict_types=1);

namespace App\Domains\Leases\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /leases/{lease}/renew — the renewal-draft payload (§D). Every field
 * is nullable: LeaseLifecycle::draftRenewal applies the predecessor
 * defaults for whatever is omitted. Term bounds are the service's rule.
 */
class RenewLeaseRequest extends FormRequest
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
            'start_date' => ['nullable', 'date'],
            'duration_months' => ['nullable', 'integer', 'min:1'],
            'monthly_rent' => ['nullable', 'numeric', 'min:0'],
            'advance_amount' => ['nullable', 'numeric', 'min:0'],
            'security_deposit_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_frequency' => ['nullable', 'string', 'max:50'],
            'council_registration_ref' => ['nullable', 'string', 'max:255'],
        ];
    }
}
