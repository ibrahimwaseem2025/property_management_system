<?php

declare(strict_types=1);

namespace App\Domains\Finance\Http\Requests;

use App\Domains\Finance\Enums\PaymentMethod;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Deposit-refund payload (§D): amount + mandatory reason, optional
 * method (default bank transfer). The `approve payouts` four-eyes gate
 * and the total-deposited cap stay in DepositService (BR-74) — a Staff
 * caller gets the service 422, never a controller bypass.
 */
final class RefundDepositRequest extends FormRequest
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
            'amount' => ['required', 'numeric', 'gt:0'],
            'reason' => ['required', 'string', 'max:500'],
            'method' => ['nullable', 'string', 'in:'.implode(',', array_column(PaymentMethod::cases(), 'value'))],
        ];
    }
}
