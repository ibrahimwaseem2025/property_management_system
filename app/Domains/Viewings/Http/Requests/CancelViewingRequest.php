<?php

declare(strict_types=1);

namespace App\Domains\Viewings\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Cancel payload (§D): the reason is mandatory (the service rejects an
 * empty/whitespace reason as well — BR discipline).
 */
class CancelViewingRequest extends FormRequest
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
