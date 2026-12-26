<?php

declare(strict_types=1);

namespace App\Domains\Maintenance\Http\Requests;

use App\Domains\Maintenance\Enums\MaintenanceCategory;
use App\Domains\Maintenance\Enums\MaintenancePriority;
use App\Domains\Property\Models\Property;
use App\Domains\Workspaces\Support\WorkspaceContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The submission contract (staff lane + portal lane — the portal reuses
 * this FormRequest per plan §D). Shape only: the reporter eligibility
 * (BR-80), branch derivation (BR-81) and the non-empty text rules stay
 * in MaintenanceLifecycle::submit. `reported_by_user_id` is deliberately
 * NOT accepted — the reporter is resolved server-side.
 */
final class StoreMaintenanceRequest extends FormRequest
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
            'property_id' => ['required', 'integer', $this->workspacePropertyRule()],
            'category' => ['required', 'string', Rule::in(array_column(MaintenanceCategory::cases(), 'value'))],
            'priority' => ['nullable', 'string', Rule::in(array_column(MaintenancePriority::cases(), 'value'))],
            'title' => ['required', 'string'],
            'description' => ['required', 'string'],
        ];
    }

    private function workspacePropertyRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            $workspace = app(WorkspaceContext::class)->current();

            if ($workspace === null || ! Property::query()
                ->where('workspace_id', $workspace->id)
                ->whereKey($value)
                ->exists()) {
                $fail(__('validation.exists', ['attribute' => $attribute]));
            }
        };
    }
}
