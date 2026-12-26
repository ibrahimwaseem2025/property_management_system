<?php

declare(strict_types=1);

namespace App\Domains\Finance\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Fee-calculation payload (§D): the period month (`YYYY-MM`). The
 * fee-authoritative-agreement gate (U5) and the one-active-fee-per-period
 * rule stay in FeeCalculator.
 */
final class CalculateFeeRequest extends FormRequest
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
            'period_month' => ['required', 'regex:/^\d{4}-\d{2}$/', 'date_format:Y-m'],
        ];
    }
}
