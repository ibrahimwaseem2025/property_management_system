<?php

declare(strict_types=1);

namespace App\Domains\Maintenance\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Resolve payload: mandatory resolution notes (the service re-checks
 * non-emptiness), optional public body.
 */
final class ResolveMaintenanceRequest extends FormRequest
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
            'resolution_notes' => ['required', 'string'],
            'body' => ['nullable', 'string'],
        ];
    }
}
