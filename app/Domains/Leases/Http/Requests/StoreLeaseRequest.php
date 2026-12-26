<?php

declare(strict_types=1);

namespace App\Domains\Leases\Http\Requests;

use App\Domains\Acquisition\Models\RentalApplication;
use App\Domains\Leases\Enums\LeasePartyRole;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Workspaces\Models\Workspace;
use App\Domains\Workspaces\Support\WorkspaceContext;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /leases — the draft-from-application payload (§D). Shape only: the
 * business gates (BR-50 approved application, BR-53 term bounds, party
 * profile activity) live in LeaseLifecycle. The snake_case payload fields
 * are mapped onto LeaseLifecycle's camelCase $terms keys by the controller.
 */
class StoreLeaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Authorization stays in the controller (manage leases + BranchAccess
        // on the application's branch).
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $workspaceId = $this->currentWorkspaceId();

        return [
            'application_id' => ['required', 'integer', 'min:1', function (string $attribute, mixed $value, Closure $fail) use ($workspaceId): void {
                // AGENTS.md: exists: runs on the default connection — resolve
                // the workspace application with an explicit workspace scope.
                $exists = RentalApplication::query()
                    ->whereKey((int) $value)
                    ->where('workspace_id', $workspaceId)
                    ->exists();

                if (! $exists) {
                    $fail(__('validation.exists'));
                }
            }],
            'start_date' => ['required', 'date'],
            'duration_months' => ['required', 'integer', 'min:1'],
            'monthly_rent' => ['nullable', 'numeric', 'min:0'],
            'advance_amount' => ['nullable', 'numeric', 'min:0'],
            'security_deposit_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_frequency' => ['nullable', 'string', 'max:50'],
            'council_registration_ref' => ['nullable', 'string', 'max:255'],
            'parties' => ['nullable', 'array', $this->exactlyOneProfileRule()],
            'parties.*.party_role' => ['required_with:parties', Rule::enum(LeasePartyRole::class)],
            'parties.*.owner_profile_id' => ['nullable', 'integer', $this->profileExistsRule(OwnerProfile::class, $workspaceId)],
            'parties.*.client_profile_id' => ['nullable', 'integer', $this->profileExistsRule(ClientProfile::class, $workspaceId)],
        ];
    }

    /**
     * LeaseParty: EXACTLY ONE of the two profile FKs is set (the model guard
     * + the CHECK constraint refuse both/neither — validate the shape here so
     * the failure is a friendly 422, not a constraint crash).
     */
    private function exactlyOneProfileRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            foreach ((array) $value as $index => $party) {
                $owner = $party['owner_profile_id'] ?? null;
                $client = $party['client_profile_id'] ?? null;

                if (($owner !== null && $owner !== '') === ($client !== null && $client !== '')) {
                    $fail(__('leases.party.exactly_one_profile').' ('.$attribute.'.'.$index.')');
                }
            }
        };
    }

    /**
     * @param  class-string  $model
     */
    private function profileExistsRule(string $model, int $workspaceId): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($model, $workspaceId): void {
            if ($value === null || $value === '') {
                return;
            }

            $exists = $model::query()
                ->whereKey((int) $value)
                ->where('workspace_id', $workspaceId)
                ->exists();

            if (! $exists) {
                $fail(__('validation.exists'));
            }
        };
    }

    private function currentWorkspaceId(): ?int
    {
        $workspace = $this->attributes->get('workspace');

        if (! $workspace instanceof Workspace) {
            $workspace = app(WorkspaceContext::class)->current();
        }

        return $workspace?->id;
    }
}
