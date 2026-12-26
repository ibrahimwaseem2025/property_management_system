<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Http\Requests;

use App\Domains\Acquisition\Enums\ApplicationSource;
use App\Domains\Acquisition\Models\ClientInquiry;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Users\Models\User;
use Closure;
use Illuminate\Validation\Rule;

/**
 * StoreApplicationRequest — POST /my/applications (01 §D). Shared by the
 * client portal and the (identity-based) staff lane; `source` is accepted
 * on the STAFF surface only — the client controller ignores it and forces
 * `client_portal`. A `client_profile_id` field does NOT exist here by
 * design: the applicant is always the authenticated user's workspace-
 * scoped profile (never a payload id).
 *
 * The term bounds (BR-53), start-date floor, rent ceiling, BR-32 cap and
 * BR-33 one-open-per-unit rule are SERVICE gates in ApplicationLifecycle.
 */
class StoreApplicationRequest extends AcquisitionFormRequest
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

        $existsInWorkspace = function (string $model) use ($workspaceId): Closure {
            return function (string $attribute, mixed $value, Closure $fail) use ($model, $workspaceId): void {
                $exists = $model::query()
                    ->where('workspace_id', $workspaceId)
                    ->whereKey((int) $value)
                    ->exists();

                if (! $exists) {
                    $fail("The selected {$attribute} is invalid.");
                }
            };
        };

        return [
            'listing_id' => ['required', 'integer', $existsInWorkspace(PropertyListing::class)],
            'requested_start_date' => ['required', 'date'],
            'requested_duration_months' => ['required', 'integer', 'min:1'],
            'offered_monthly_rent' => ['nullable', 'numeric', 'min:0'],
            'message' => ['nullable', 'string'],
            'source' => ['nullable', 'string', Rule::in(array_column(ApplicationSource::cases(), 'value'))],
            'inquiry_id' => ['nullable', 'integer', $existsInWorkspace(ClientInquiry::class)],
            'assigned_to_user_id' => ['nullable', 'integer', function (string $attribute, mixed $value, Closure $fail) use ($workspaceId): void {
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
