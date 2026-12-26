<?php

declare(strict_types=1);

namespace App\Domains\Maintenance\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Reopen payload (staff lane + portal lane): a mandatory body the staff
 * can act on.
 */
final class ReopenMaintenanceRequest extends FormRequest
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
        ];
    }
}
