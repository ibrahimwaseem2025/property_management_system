<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Http\Requests;

use App\Domains\Workspaces\Models\Workspace;
use App\Domains\Workspaces\Support\WorkspaceContext;
use Illuminate\Foundation\Http\FormRequest;
use InvalidArgumentException;

/**
 * Shared base for the Acquisition FormRequests (07 §3): authorization
 * stays in the policies + controllers (`authorize()` is always true) and
 * `rules()` validates SHAPE only. Tenant-scoped existence checks resolve
 * against the ACTIVE workspace — the middleware-resolved tenant from the
 * request attributes, with the WorkspaceContext fallback (the same
 * resolution order `ListingController::currentTenant()` uses).
 */
abstract class AcquisitionFormRequest extends FormRequest
{
    /**
     * The validated payload (the `safe()` bag's array form — controllers
     * never read raw input after validation).
     *
     * @return array<string, mixed>
     */
    public function validatedFields(): array
    {
        return $this->safe()->all();
    }

    /**
     * The active workspace id for workspace-scoped existence checks. The
     * `exists:`/unique rules run on the DEFAULT connection (AGENTS.md), so
     * every tenant row is validated through a closure query scoped by this
     * id — never a bare `exists:table,id`.
     */
    protected function workspaceId(): int
    {
        $workspace = $this->attributes->get('workspace');

        if (! $workspace instanceof Workspace) {
            $workspace = app(WorkspaceContext::class)->current();
        }

        if (! $workspace instanceof Workspace) {
            throw new InvalidArgumentException('Workspace context is required.');
        }

        return (int) $workspace->id;
    }
}
