<?php

declare(strict_types=1);

namespace App\Domains\Maintenance\Http\Requests;

use App\Domains\Maintenance\Enums\MaintenanceUpdateVisibility;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Progress-note payload: the body is mandatory; the visibility rides the
 * BR-82 vocabulary (defaults to public — applied in the controller). The
 * staff gate (`manage maintenance`) is the controller's/policy's job —
 * the service does not assert the actor.
 */
final class ProgressUpdateRequest extends FormRequest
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
            'body' => ['required', 'string'],
            'visibility' => ['nullable', 'string', Rule::in(array_column(MaintenanceUpdateVisibility::cases(), 'value'))],
        ];
    }
}
