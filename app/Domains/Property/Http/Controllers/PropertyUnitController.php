<?php

declare(strict_types=1);

namespace App\Domains\Property\Http\Controllers;

use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyUnit;
use App\Domains\Property\Policies\PropertyPolicy;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Http\Controllers\Controller;
use App\Support\Concerns\BroadcastsResourceChanges;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Property unit management (Phase R2) — add/edit/soft-delete rentable
 * units under an approved property. The unit's `operational_status` is the
 * CONDITION axis only: listing availability (R3) and occupancy (R6,
 * derived) live elsewhere by design, and this controller accepts neither.
 */
class PropertyUnitController extends Controller
{
    use BroadcastsResourceChanges;

    public function store(Request $request, Property $property): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $this->assertManage($request->user(), $workspace, $property);

        $data = $request->validate($this->fieldRules());

        $unit = PropertyUnit::create([
            'workspace_id' => $workspace->id,
            'property_id' => $property->id,
            ...$data,
        ]);

        $this->broadcastResourceChanged('properties', 'updated', $property->id, $workspace->id);

        return back()->with('success', __('properties.unit.created', ['code' => $unit->unit_code]));
    }

    public function update(Request $request, Property $property, PropertyUnit $unit): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $this->assertManage($request->user(), $workspace, $property);
        $this->assertUnit($property, $unit);

        $data = $request->validate($this->fieldRules());

        $unit->update($data);

        $this->broadcastResourceChanged('properties', 'updated', $property->id, $workspace->id);

        return back()->with('success', __('properties.unit.updated'));
    }

    public function destroy(Request $request, Property $property, PropertyUnit $unit): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $this->assertManage($request->user(), $workspace, $property);
        $this->assertUnit($property, $unit);

        $unit->delete(); // soft — the unit's advertising history survives

        $this->broadcastResourceChanged('properties', 'updated', $property->id, $workspace->id);

        return back()->with('success', __('properties.unit.deleted'));
    }

    // ── Internals ───────────────────────────────────────────────────────────

    /**
     * @return array<string, array<int, mixed>>
     */
    private function fieldRules(): array
    {
        return [
            'unit_code' => ['required', 'string', 'max:50'],
            'floor_number' => ['nullable', 'integer', 'min:-5', 'max:500'],
            'bedrooms' => ['required', 'integer', 'min:1', 'max:100'],
            'bathrooms' => ['nullable', 'numeric', 'min:0', 'max:99.5'],
            'area_sqm' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'furnished_status' => ['required', Rule::in(['unfurnished', 'semi_furnished', 'furnished'])],
            'operational_status' => ['sometimes', Rule::in(['active', 'under_maintenance', 'unavailable', 'retired'])],
        ];
    }

    private function assertManage(User $user, Workspace $workspace, Property $property): void
    {
        abort_unless($user->can('manage properties'), 403);
        abort_unless((new PropertyPolicy)->manage($user, $property, $workspace), 404);
        abort_unless((int) $property->workspace_id === (int) $workspace->id, 404);
    }

    /** The unit must belong to the routed property (composite-FK mirror). */
    private function assertUnit(Property $property, PropertyUnit $unit): void
    {
        abort_unless((int) $unit->property_id === (int) $property->id, 404);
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
