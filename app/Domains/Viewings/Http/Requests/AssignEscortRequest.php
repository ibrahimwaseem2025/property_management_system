<?php

declare(strict_types=1);

namespace App\Domains\Viewings\Http\Requests;

use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Support\WorkspaceContext;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Assign (or re-point) the escort — a workspace member. The BR-42
 * collision check is ViewingLifecycle's.
 */
class AssignEscortRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'staff_user_id' => ['required', 'integer', $this->workspaceUserRule()],
        ];
    }

    private function workspaceId(): ?int
    {
        $workspace = $this->attributes->get('workspace') ?? app(WorkspaceContext::class)->current();

        return $workspace !== null ? (int) $workspace->id : null;
    }

    /**
     * exists: runs on the default connection — validate the membership via
     * a closure over the workspace pivot so a foreign workspace id can
     * never be accepted.
     */
    private function workspaceUserRule(): Closure
    {
        $workspaceId = $this->workspaceId();

        return function (string $attribute, mixed $value, Closure $fail) use ($workspaceId): void {
            if (! is_numeric($value) || $workspaceId === null) {
                $fail(__('viewings.validation.workspace_staff'));

                return;
            }

            $member = User::query()
                ->whereKey((int) $value)
                ->whereHas('workspaces', fn ($query) => $query->whereKey($workspaceId))
                ->exists();

            if (! $member) {
                $fail(__('viewings.validation.workspace_staff'));
            }
        };
    }
}
