<?php

declare(strict_types=1);

namespace App\Domains\Maintenance\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Cancel payload: a mandatory reason (written as an internal update by
 * the service). Submitted/triaged-only stays a service rule (ST-07).
 */
final class CancelMaintenanceRequest extends FormRequest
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
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}
