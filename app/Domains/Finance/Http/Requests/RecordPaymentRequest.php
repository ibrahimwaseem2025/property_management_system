<?php

declare(strict_types=1);

namespace App\Domains\Finance\Http\Requests;

use App\Domains\Files\Models\FileItem;
use App\Domains\Finance\Enums\PaymentMethod;
use App\Domains\Finance\Enums\PaymentType;
use App\Domains\Workspaces\Support\WorkspaceContext;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Record-payment payload (§D). Shape only — the amount > 0, dedup and
 * BR-76 branch gates live in PaymentRecorder. snake_case keys map to the
 * service's camelCase `paidAt`/`externalReference`/`proofFileItemId` in
 * the controller.
 */
final class RecordPaymentRequest extends FormRequest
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
        $workspaceId = app(WorkspaceContext::class)->id();

        return [
            'amount' => ['required', 'numeric', 'gt:0'],
            'method' => ['required', 'string', 'in:'.implode(',', array_column(PaymentMethod::cases(), 'value'))],
            'paid_at' => ['required', 'date'],
            'type' => ['nullable', 'string', 'in:'.implode(',', array_column(PaymentType::cases(), 'value'))],
            'external_reference' => ['nullable', 'string', 'max:255'],
            'proof_file_item_id' => [
                'nullable',
                'integer',
                function (string $attribute, mixed $value, Closure $fail) use ($workspaceId): void {
                    if ($workspaceId === null) {
                        $fail('A workspace context is required.');

                        return;
                    }

                    $exists = FileItem::query()
                        ->where('workspace_id', $workspaceId)
                        ->whereKey((int) $value)
                        ->exists();

                    if (! $exists) {
                        $fail('The proof file does not exist in this workspace.');
                    }
                },
            ],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * The service payload: camelCase keys exactly as PaymentRecorder::record
     * reads them.
     *
     * @return array<string, mixed>
     */
    public function serviceData(): array
    {
        $data = [
            'amount' => $this->input('amount'),
            'method' => $this->string('method')->toString(),
            'paidAt' => $this->string('paid_at')->toString(),
        ];

        if ($this->filled('type')) {
            $data['type'] = $this->string('type')->toString();
        }

        if ($this->filled('external_reference')) {
            $data['externalReference'] = $this->string('external_reference')->toString();
        }

        if ($this->filled('proof_file_item_id')) {
            $data['proofFileItemId'] = (int) $this->input('proof_file_item_id');
        }

        if ($this->filled('notes')) {
            $data['notes'] = $this->string('notes')->toString();
        }

        return $data;
    }
}
