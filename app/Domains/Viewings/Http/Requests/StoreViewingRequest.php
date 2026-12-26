<?php

declare(strict_types=1);

namespace App\Domains\Viewings\Http\Requests;

use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Support\WorkspaceContext;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Schedule-a-viewing payload (02-VIEWINGS-HTTP.md §D). Shape only: the
 * tenant existence checks are workspace-scoped exists rules, the escort is
 * a closure rule over the workspace membership (exists: runs on the
 * default connection — AGENTS.md). Business gates (BR-40 listing live,
 * BR-41 future, BR-42 escort collision, inquiry conversion) stay in
 * ViewingLifecycle.
 */
class StoreViewingRequest extends FormRequest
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
        $workspaceId = $this->workspaceId();

        return [
            'listing_id' => ['required', 'integer', Rule::exists('property_listings', 'id')->where('workspace_id', $workspaceId)],
            'client_profile_id' => ['required', 'integer', Rule::exists('client_profiles', 'id')->where('workspace_id', $workspaceId)],
            'scheduled_at' => ['required', 'date'],
            'staff_user_id' => ['nullable', 'integer', $this->workspaceUserRule($workspaceId)],
            'inquiry_id' => ['nullable', 'integer', Rule::exists('client_inquiries', 'id')->where('workspace_id', $workspaceId)],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    private function workspaceId(): ?int
    {
        $workspace = $this->attributes->get('workspace') ?? app(WorkspaceContext::class)->current();

        return $workspace !== null ? (int) $workspace->id : null;
    }

    /**
     * The escort must be a member of the active workspace — a foreign
     * workspace id can never be accepted through `exists:`.
     */
    private function workspaceUserRule(?int $workspaceId): Closure
    {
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
