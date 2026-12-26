<?php

declare(strict_types=1);

namespace App\Domains\Finance\Http\Requests;

use App\Domains\Finance\Models\Payment;
use App\Domains\Finance\Models\RentSchedule;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Allocation payload (§D): an optional explicit plan of
 * `{rent_schedule_id, amount}` pairs. An empty/omitted plan auto-allocates
 * oldest-due-first inside AllocationService. The shape gate verifies each
 * planned schedule belongs to the PAYMENT's lease in this workspace; the
 * two-sided caps (payment remainder / schedule room) stay in the service.
 */
final class AllocatePaymentRequest extends FormRequest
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
            'plan' => ['nullable', 'array'],
            'plan.*.rent_schedule_id' => ['required', 'integer', function (string $attribute, mixed $value, Closure $fail): void {
                $payment = $this->route('payment');

                if (! $payment instanceof Payment) {
                    $fail('The payment must be bound before validating the plan.');

                    return;
                }

                $belongs = RentSchedule::query()
                    ->where('workspace_id', $payment->workspace_id)
                    ->where('lease_id', $payment->lease_id)
                    ->whereKey((int) $value)
                    ->exists();

                if (! $belongs) {
                    $fail('The planned schedule does not belong to the payment\'s lease.');
                }
            }],
            'plan.*.amount' => ['required', 'numeric', 'gt:0'],
        ];
    }

    /**
     * The plan keyed by schedule id → amount, exactly as
     * AllocationService::allocate reads it.
     *
     * @return array<int, string>
     */
    public function plan(): array
    {
        /** @var list<array<string, mixed>> $entries */
        $entries = (array) $this->input('plan', []);

        $plan = [];

        foreach ($entries as $entry) {
            $scheduleId = (int) ($entry['rent_schedule_id'] ?? 0);
            $amount = (string) ($entry['amount'] ?? '0');

            if ($scheduleId > 0) {
                $plan[$scheduleId] = $amount;
            }
        }

        return $plan;
    }
}
