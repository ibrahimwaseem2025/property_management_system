<?php

declare(strict_types=1);

namespace App\Domains\Viewings\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Reschedule payload (§D). The future check (BR-41) and the escort
 * collision re-check (BR-42) are re-applied by ViewingLifecycle::reschedule
 * — never duplicated here.
 */
class RescheduleViewingRequest extends FormRequest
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
            'scheduled_at' => ['required', 'date'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
