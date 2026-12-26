<?php

declare(strict_types=1);

namespace App\Domains\Finance\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Fee-void payload (§D): the reason is mandatory (the service refuses an
 * empty one too). Voiding is the recompute trail — nothing is deleted.
 */
final class VoidFeeRequest extends FormRequest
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
