<?php

declare(strict_types=1);

namespace App\Domains\Maintenance\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Triage payload: an optional public note (plan §D).
 */
final class TriageRequest extends FormRequest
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
            'note' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
