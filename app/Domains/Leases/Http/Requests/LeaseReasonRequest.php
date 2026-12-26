<?php

declare(strict_types=1);

namespace App\Domains\Leases\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The reason-bearing mutations: POST /leases/{lease}/cancel and
 * /leases/{lease}/terminate (§D). The service rejects an empty reason —
 * the shape gate lives here.
 */
class LeaseReasonRequest extends FormRequest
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
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}
