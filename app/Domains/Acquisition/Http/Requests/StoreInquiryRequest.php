<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Http\Requests;

use App\Domains\Acquisition\Enums\InquirySource;
use App\Domains\Branches\Models\Branch;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Users\Models\User;
use Closure;
use Illuminate\Validation\Rule;

/**
 * StoreInquiryRequest — the intake payload for POST /inquiries (01 §D).
 * The "profile XOR name+contact" identifiability invariant is a BUSINESS
 * gate: InquiryLifecycle::create enforces it (the front desk may submit a
 * partially filled form and fix it), so the shape here stays nullable.
 *
 * `status` and `client_profile_id` are not mass-assignable on the model —
 * the lifecycle owns both.
 */
class StoreInquiryRequest extends AcquisitionFormRequest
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
            'client_profile_id' => ['nullable', 'integer', $existsInWorkspace(ClientProfile::class)],
            'listing_id' => ['nullable', 'integer', $existsInWorkspace(PropertyListing::class)],
            'property_id' => ['nullable', 'integer', $existsInWorkspace(Property::class)],
            'branch_id' => ['nullable', 'integer', $existsInWorkspace(Branch::class)],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:50'],
            'contact_email' => ['nullable', 'string', 'email', 'max:255'],
            'source' => ['nullable', 'string', Rule::in(array_column(InquirySource::cases(), 'value'))],
            'subject' => ['nullable', 'string', 'max:255'],
            'message' => ['nullable', 'string'],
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
