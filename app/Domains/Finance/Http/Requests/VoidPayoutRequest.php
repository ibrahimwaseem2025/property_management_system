<?php

declare(strict_types=1);

namespace App\Domains\Finance\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Payout-void payload (§D): the reason is mandatory (the service refuses
 * an empty one too). A PAID payout is locked history — the state gate
 * stays in PayoutCalculator::void.
 */
final class VoidPayoutRequest extends FormRequest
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
