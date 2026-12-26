<?php

declare(strict_types=1);

namespace App\Domains\Finance\Http\Requests;

use App\Domains\Finance\Enums\DepositTransactionType;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Deposit-movement payload (§D): a positive amount and the movement
 * type; a deduction REQUIRES a reason (§17.5.6 — the service refuses an
 * empty one as well). The negative-balance and totals-drift gates stay
 * in DepositService.
 */
final class RecordDepositMovementRequest extends FormRequest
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
            'type' => ['required', 'string', 'in:'.implode(',', array_column(DepositTransactionType::cases(), 'value'))],
            'amount' => ['required', 'numeric', 'gt:0'],
            'reason' => ['nullable', 'string', 'max:500', 'required_if:type,deduction'],
            'reference' => ['nullable', 'string', 'max:255'],
        ];
    }
}
