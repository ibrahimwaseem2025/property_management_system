<?php

declare(strict_types=1);

namespace App\Domains\Finance\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Mark-payout-paid payload (§D): the bank transfer reference is
 * mandatory and is stamped as the payout's reference by
 * PayoutCalculator::markPaid. The `approve payouts` four-eyes gate and
 * the approved-only state gate stay in the service.
 */
final class MarkPayoutPaidRequest extends FormRequest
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
            'bank_reference' => ['required', 'string', 'max:255'],
        ];
    }
}
