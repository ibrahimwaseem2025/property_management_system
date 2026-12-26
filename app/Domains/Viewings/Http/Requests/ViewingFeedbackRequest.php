<?php

declare(strict_types=1);

namespace App\Domains\Viewings\Http\Requests;

use App\Domains\Viewings\Enums\ViewingSentiment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Record-or-amend feedback payload (§D). The BR-44 minimum (interested)
 * is re-enforced by ViewingLifecycle::recordFeedback; the service upserts
 * the ONE feedback row per viewing (BR-44/UNIQUE(viewing_id)). The
 * category ids are global reference rows (active only) — the pivot sync
 * rides the controller.
 */
class ViewingFeedbackRequest extends FormRequest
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
            'interested' => ['required', 'boolean'],
            'sentiment' => ['nullable', Rule::in(array_column(ViewingSentiment::cases(), 'value'))],
            'comments' => ['nullable', 'string'],
            'owner_summary' => ['nullable', 'string'],
            'category_ids' => ['nullable', 'array'],
            'category_ids.*' => [
                'integer',
                Rule::exists('viewing_feedback_categories', 'id')->where('is_active', true),
            ],
        ];
    }
}
