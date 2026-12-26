<?php

declare(strict_types=1);

namespace App\Domains\Finance\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Allocation-reversal payload (§D): the reason is mandatory (the service
 * refuses an empty one too — 422 either way). The row is never deleted:
 * the soft-reversal walk is AllocationService::reverseAllocation.
 */
final class ReverseAllocationRequest extends FormRequest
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
