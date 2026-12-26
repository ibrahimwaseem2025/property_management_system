<?php

declare(strict_types=1);

namespace App\Domains\Viewings\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * No-show payload (§D): the reason is optional context for the history row.
 */
class NoShowViewingRequest extends FormRequest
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
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
