<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Http\Requests;

use App\Domains\Profiles\Models\ClientProfile;
use Closure;

/**
 * RunMatchRequest — POST /matches/run (01 §D). The client profile must
 * live in the ACTIVE workspace (BR-17 matchability — active profile,
 * verified phone, default preference with a max budget — stays in
 * MatchmakerService::assertMatchable; the shape here never duplicates it).
 * `trigger` is fixed to `manual` server-side.
 */
class RunMatchRequest extends AcquisitionFormRequest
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
