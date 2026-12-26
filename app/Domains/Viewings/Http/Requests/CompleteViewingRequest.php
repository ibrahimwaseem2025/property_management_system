<?php

declare(strict_types=1);

namespace App\Domains\Viewings\Http\Requests;

use App\Domains\Viewings\Enums\ViewingSentiment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Complete-a-viewing payload (§D). The escort-presence gate and the BR-44
 * feedback minimum (the interested flag at minimum) are enforced by
 * ViewingLifecycle::complete in the same transaction — the request only
 * validates the shape of the optional inline feedback.
 */
class CompleteViewingRequest extends FormRequest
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
            'completed_at' => ['nullable', 'date'],
            'feedback' => ['nullable', 'array'],
            'feedback.interested' => ['nullable', 'boolean'],
            'feedback.sentiment' => ['nullable', Rule::in(array_column(ViewingSentiment::cases(), 'value'))],
            'feedback.comments' => ['nullable', 'string'],
            'feedback.owner_summary' => ['nullable', 'string'],
        ];
    }
}
