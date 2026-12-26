<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Http\Requests;

use App\Domains\Profiles\Models\ClientProfile;
use Closure;

/**
 * IdentifyInquiryRequest — POST /inquiries/{clientInquiry}/identify
 * (01 §D). The profile must live in the ACTIVE workspace; the "set once,
 * never re-pointed" rule is the lifecycle's (InvalidInquiryTransition →
 * 422 in the controller).
 */
class IdentifyInquiryRequest extends AcquisitionFormRequest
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
            'client_profile_id' => ['required', 'integer', function (string $attribute, mixed $value, Closure $fail) use ($workspaceId): void {
                $exists = ClientProfile::query()
                    ->where('workspace_id', $workspaceId)
                    ->whereKey((int) $value)
                    ->exists();

                if (! $exists) {
                    $fail('The selected client_profile_id is invalid.');
                }
            }],
        ];
    }
}
