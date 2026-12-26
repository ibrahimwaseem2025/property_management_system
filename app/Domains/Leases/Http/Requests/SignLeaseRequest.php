<?php

declare(strict_types=1);

namespace App\Domains\Leases\Http\Requests;

use App\Domains\Leases\Enums\LeaseSignatureMethod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST .../signatures/{leaseSignature}/sign — the signature payload (§D).
 * The evidence columns (ip_address, user_agent) are injected server-side by
 * the controller; the snake_case payload fields are mapped onto
 * SignatureService::sign's camelCase keys there. Signature identity, lease
 * state and the hash tamper guard are the service's rules.
 */
class SignLeaseRequest extends FormRequest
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
            'method' => ['required', Rule::enum(LeaseSignatureMethod::class)],
            'typed_name' => ['nullable', 'string', 'max:255', 'required_if:method,'.LeaseSignatureMethod::TypedName->value],
            'drawn_png' => ['nullable', 'string', 'required_if:method,'.LeaseSignatureMethod::Drawn->value],
            'consent_text_version' => ['nullable', 'string', 'max:50'],
        ];
    }
}
