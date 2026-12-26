<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Http\Requests;

use App\Domains\Users\Models\User;
use Closure;

/**
 * AssignInquiryRequest — POST /inquiries/{clientInquiry}/assign (01 §D).
 * The assignee must be a member of the ACTIVE workspace (closure rule —
 * users validate via the pivot, `exists:` alone would ignore tenancy).
 */
class AssignInquiryRequest extends AcquisitionFormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $workspaceId = $this->workspaceId();

        return [
            'assigned_to_user_id' => ['required', 'integer', function (string $attribute, mixed $value, Closure $fail) use ($workspaceId): void {
                $exists = User::query()
                    ->whereKey((int) $value)
                    ->whereHas('workspaces', fn ($q) => $q->whereKey($workspaceId))
                    ->exists();

                if (! $exists) {
                    $fail('The selected assigned_to_user_id is invalid.');
                }
            }],
        ];
    }
}
