<?php

declare(strict_types=1);

namespace App\Domains\Leases\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST .../signatures/{leaseSignature}/decline — the decline payload (§D).
 * The service rejects an empty reason; the identity/state gates are the
 * service's rules.
 */
class DeclineSignatureRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Authorization stays in LeaseSignaturePolicy::sign (own row only).
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}
