<?php

declare(strict_types=1);

namespace App\Domains\Maintenance\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Portal visibility payload (BR-82): both audience flags are explicit —
 * the staff caller states the full matrix, not a single toggle.
 */
final class SetPortalVisibilityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'is_owner_visible' => ['required', 'boolean'],
            'is_client_visible' => ['required', 'boolean'],
        ];
    }
}
