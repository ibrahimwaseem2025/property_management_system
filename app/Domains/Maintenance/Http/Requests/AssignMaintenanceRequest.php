<?php

declare(strict_types=1);

namespace App\Domains\Maintenance\Http\Requests;

use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Support\WorkspaceContext;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Assign payload: the assignee must be a member of the active workspace
 * (closure rule — `exists:` would run on the default connection, see
 * AGENTS.md). The service additionally asserts staff standing
 * (`isStaffUser`) — that business gate is not duplicated here.
 */
final class AssignMaintenanceRequest extends FormRequest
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
            'assignee_user_id' => ['required', 'integer', $this->workspaceMemberRule()],
            'note' => ['nullable', 'string', 'max:1000'],
        ];
    }

    private function workspaceMemberRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            $workspace = app(WorkspaceContext::class)->current();

            if ($workspace === null || ! User::query()
                ->whereKey($value)
                ->whereHas('workspaces', fn ($q) => $q->whereKey($workspace->id))
                ->exists()) {
                $fail(__('validation.exists', ['attribute' => $attribute]));
            }
        };
    }
}
