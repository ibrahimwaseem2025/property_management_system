<?php

declare(strict_types=1);

namespace App\Domains\Property\Http\Controllers;

use App\Domains\Files\Models\FileItem;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyMedia;
use App\Domains\Property\Policies\PropertyPolicy;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Http\Controllers\Controller;
use App\Support\Concerns\BroadcastsResourceChanges;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Property gallery management (Phase R2) — metadata rows over the kit's
 * file_items (the property is a FileOwner; uploads go through the generic
 * entity-files endpoints). Caption/order/primary live HERE, never a copy
 * of the file. One primary image per property (partial unique + the
 * friendly 422 the endpoint adds on top).
 */
class PropertyMediaController extends Controller
{
    use BroadcastsResourceChanges;

    public function store(Request $request, Property $property): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $this->assertManage($request->user(), $workspace, $property);

        $data = $request->validate($this->fieldRules());

        if ($data['is_primary'] ?? false) {
            // Friendly 422 in front of the partial unique index.
            $taken = PropertyMedia::query()
                ->where('property_id', $property->id)
                ->where('is_primary', true)
                ->exists();
            if ($taken) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'is_primary' => __('properties.media.primary_taken'),
                ]);
            }
        }

        $media = PropertyMedia::create([
            'workspace_id' => $workspace->id,
            'property_id' => $property->id,
            ...$data,
        ]);

        $this->broadcastResourceChanged('properties', 'updated', $property->id, $workspace->id);

        return back()->with('success', __('properties.media.created'));
    }

    public function update(Request $request, Property $property, PropertyMedia $media): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $this->assertManage($request->user(), $workspace, $property);
        $this->assertMedia($property, $media);

        $data = $request->validate($this->fieldRules());

        if (($data['is_primary'] ?? false) && ! $media->is_primary) {
            $taken = PropertyMedia::query()
                ->where('property_id', $property->id)
                ->where('is_primary', true)
                ->whereKeyNot($media->id)
                ->exists();
            if ($taken) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'is_primary' => __('properties.media.primary_taken'),
                ]);
            }
        }

        $media->update($data);

        $this->broadcastResourceChanged('properties', 'updated', $property->id, $workspace->id);

        return back()->with('success', __('properties.media.updated'));
    }

    public function setPrimary(Request $request, Property $property, PropertyMedia $media): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $this->assertManage($request->user(), $workspace, $property);
        $this->assertMedia($property, $media);

        // Demote the current primary, promote this row — still one primary.
        PropertyMedia::query()
            ->where('property_id', $property->id)
            ->where('is_primary', true)
            ->whereKeyNot($media->id)
            ->update(['is_primary' => false]);

        $media->forceFill(['is_primary' => true])->save();

        $this->broadcastResourceChanged('properties', 'updated', $property->id, $workspace->id);

        return back()->with('success', __('properties.media.primary_set'));
    }

    public function destroy(Request $request, Property $property, PropertyMedia $media): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $this->assertManage($request->user(), $workspace, $property);
        $this->assertMedia($property, $media);

        $media->delete(); // metadata row only — the file_item stays put

        $this->broadcastResourceChanged('properties', 'updated', $property->id, $workspace->id);

        return back()->with('success', __('properties.media.deleted'));
    }

    // ── Internals ───────────────────────────────────────────────────────────

    /**
     * @return array<string, array<int, mixed>>
     */
    private function fieldRules(): array
    {
        return [
            'file_item_id' => [
                'required',
                'integer',
                // The file must exist in THIS workspace — no cross-tenant
                // gallery pointers.
                Rule::exists('file_items', 'id')->where('workspace_id', $this->currentWorkspaceId()),
            ],
            'caption' => ['nullable', 'string', 'max:255'],
            'display_order' => ['sometimes', 'integer', 'min:0', 'max:999'],
            'is_primary' => ['sometimes', 'boolean'],
        ];
    }

    private function currentWorkspaceId(): ?int
    {
        return app(\App\Domains\Workspaces\Support\WorkspaceContext::class)->id();
    }

    private function assertManage(User $user, Workspace $workspace, Property $property): void
    {
        abort_unless($user->can('manage properties'), 403);
        abort_unless((new PropertyPolicy)->manage($user, $property, $workspace), 404);
        abort_unless((int) $property->workspace_id === (int) $workspace->id, 404);
    }

    /** The media row must belong to the routed property (composite-FK mirror). */
    private function assertMedia(Property $property, PropertyMedia $media): void
    {
        abort_unless((int) $media->property_id === (int) $property->id, 404);
    }

    private function currentTenant(Request $request): Workspace
    {
        $workspace = $request->attributes->get('workspace');
        if ($workspace instanceof Workspace) {
            return $workspace;
        }

        $slug = config('workspaces.default_workspace_slug');
        $fallback = $slug ? Workspace::query()->where('slug', $slug)->first() : null;
        abort_if($fallback === null, 404);

        return $fallback;
    }
}
