<?php

declare(strict_types=1);

namespace App\Domains\Property\Http\Controllers;

use App\Domains\Branches\Services\BranchAccess;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Policies\PropertyPolicy;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Http\Controllers\Controller;
use App\Support\Concerns\BroadcastsResourceChanges;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Approved-property management (Phase R2) — the staff surface over the
 * approved physical records: listing/detail with the real relationships
 * (units, ownership history, agreements, media), condition lifecycle and
 * soft-delete. Authorization rides the PropertyPolicy (view/manage/verify,
 * workspace-scoped) + the assertBelongs 404 pattern. Owners read their own
 * properties through the ownership relation — no properties permission
 * needed for that (profile-identity based, like R1).
 */
class PropertyController extends Controller
{
    use BroadcastsResourceChanges;

    /** Page size for the index list. */
    private const PER_PAGE = 20;

    public function index(Request $request): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        $canView = $user->can('view properties') || $user->can('manage properties') || $user->can('verify properties');
        abort_unless($canView || $this->ownPropertyIds($user, $workspace)->isNotEmpty(), 403);

        $ownIds = $this->ownPropertyIds($user, $workspace);

        // UD-01 branch isolation (H2.1/H2.2): staff see their branches only,
        // server-side derived — a frontend branch filter can never widen it.
        $branchAccess = app(BranchAccess::class);
        $unrestricted = $canView && $branchAccess->isUnrestricted($user, $workspace->id);
        $visibleBranchIds = $canView && ! $unrestricted
            ? $branchAccess->branchIdsFor($user, $workspace->id)
            : null;

        $query = Property::query()
            ->with(['propertyType', 'island', 'branch', 'units'])
            ->when(! $canView && $ownIds->isNotEmpty(), fn (Builder $q) => $q->whereKey($ownIds))
            ->when($canView && $visibleBranchIds !== null, fn (Builder $q) => $q->whereIn('branch_id', $visibleBranchIds))
            ->when($request->filled('operational_status'), fn (Builder $q) => $q->where('operational_status', (string) $request->string('operational_status')))
            ->when($request->filled('branch_id'), function (Builder $q) use ($request, $canView, $visibleBranchIds): void {
                $requested = (int) $request->input('branch_id');

                if ($canView && $visibleBranchIds !== null) {
                    // A foreign branch filter yields an empty result, never a leak.
                    $q->whereIn('branch_id', array_values(array_intersect($visibleBranchIds, [$requested])));

                    return;
                }

                $q->where('branch_id', $requested);
            })
            ->when($request->string('q')->toString(), function (Builder $q, string $search): void {
                $op = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(function (Builder $w) use ($like, $op): void {
                    $w->where('property_code', $op, $like)
                        ->orWhere('name', $op, $like)
                        ->orWhere('goalhi', $op, $like)
                        ->orWhere('house_name', $op, $like);
                });
            })
            ->orderBy('property_code');

        $properties = $query->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (Property $row): array => $this->row($row));

        return Inertia::render('Properties/Index', [
            'properties' => $properties,
            'can_manage' => $user->can('manage properties'),
            'is_owner_view' => ! $canView,
            'visible_branches' => $canView ? $branchAccess->visibleBranches($user, $workspace->id) : [],
            'filters' => [
                'q' => $request->string('q')->toString() ?: null,
                'operational_status' => $request->string('operational_status')->toString() ?: null,
                'branch_id' => $request->filled('branch_id') ? (int) $request->input('branch_id') : null,
            ],
        ]);
    }

    public function show(Request $request, Property $property): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        $this->assertView($user, $workspace, $property);

        $property->load(['propertyType', 'island', 'localArea', 'branch', 'creator', 'updater']);

        return Inertia::render('Properties/Show', [
            'property' => [
                'id' => $property->id,
                'property_code' => $property->property_code,
                'name' => $property->name,
                'description' => $property->description,
                'property_type' => ['id' => $property->propertyType->id, 'name' => $property->propertyType->name],
                'island' => ['id' => $property->island->id, 'name' => $property->island->name],
                'local_area' => $property->localArea?->only(['id', 'name']),
                'branch' => $property->branch->only(['id', 'name']),
                'address' => [
                    'house_name' => $property->house_name,
                    'plot_name' => $property->plot_name,
                    'goalhi' => $property->goalhi,
                    'address_line' => $property->address_line,
                ],
                'operational_status' => $property->operational_status->value,
                'year_built' => $property->year_built,
                'total_floors' => $property->total_floors,
                'created_by' => $property->creator->fullName(),
                'created_at' => $property->created_at?->toISOString(),
            ],
            'units' => $property->units()->orderBy('unit_code')->get()->map(fn ($unit): array => [
                'id' => $unit->id,
                'unit_code' => $unit->unit_code,
                'floor_number' => $unit->floor_number,
                'bedrooms' => $unit->bedrooms,
                'bathrooms' => $unit->bathrooms !== null ? (float) $unit->bathrooms : null,
                'area_sqm' => $unit->area_sqm !== null ? (float) $unit->area_sqm : null,
                'furnished_status' => $unit->furnished_status->value,
                'operational_status' => $unit->operational_status->value,
            ])->all(),
            'ownerships' => $property->ownerships()->with('ownerProfile.user')->orderByDesc('valid_from')->get()->map(fn ($row): array => [
                'id' => $row->id,
                'owner' => ['id' => $row->ownerProfile->id, 'name' => $row->ownerProfile->user->fullName()],
                'ownership_percentage' => $row->ownership_percentage !== null ? (float) $row->ownership_percentage : null,
                'valid_from' => $row->valid_from->toDateString(),
                'valid_until' => $row->valid_until?->toDateString(),
                'verification_status' => $row->verification_status->value,
                'is_current' => $row->isCurrent(),
            ])->all(),
            'current_ownership_sum' => number_format($property->currentOwnershipSum(), 2, '.', ''),
            'agreements' => $property->agreements()->with('ownerProfile.user')->orderByDesc('effective_from')->get()->map(fn ($row): array => [
                'id' => $row->id,
                'agreement_reference' => $row->agreement_reference,
                'status' => $row->status->value,
                'owner' => ['id' => $row->ownerProfile->id, 'name' => $row->ownerProfile->user->fullName()],
                'effective_from' => $row->effective_from->toDateString(),
                'effective_until' => $row->effective_until?->toDateString(),
                'fee_type' => $row->fee_type?->value,
                'fee_value' => $row->fee_value !== null ? (float) $row->fee_value : null,
            ])->all(),
            'media' => $property->media()->ordered()->get()->map(fn ($row): array => [
                'id' => $row->id,
                'file_item_id' => $row->file_item_id,
                'caption' => $row->caption,
                'display_order' => $row->display_order,
                'is_primary' => $row->is_primary,
            ])->all(),
            'can' => [
                'manage' => $user->can('manage properties'),
                'verify' => $user->can('verify properties'),
            ],
        ]);
    }

    public function update(Request $request, Property $property): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        $this->assertManage($user, $workspace, $property);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:5000'],
            'local_area_id' => ['nullable', 'integer', Rule::exists('local_areas', 'id')],
            'house_name' => ['nullable', 'string', 'max:150'],
            'plot_name' => ['nullable', 'string', 'max:150'],
            'goalhi' => ['nullable', 'string', 'max:150'],
            'address_line' => ['nullable', 'string', 'max:2000'],
            'year_built' => ['nullable', 'integer', 'min:1800', 'max:2100'],
            'total_floors' => ['nullable', 'integer', 'min:0', 'max:200'],
        ]);

        $data['updated_by_user_id'] = $user->id;
        $property->update($data);

        $this->broadcastResourceChanged('properties', 'updated', $property->id, $workspace->id);

        return back()->with('success', __('properties.property.updated'));
    }

    public function updateOperationalStatus(Request $request, Property $property): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        $this->assertManage($user, $workspace, $property);

        $data = $request->validate([
            'operational_status' => ['required', Rule::in(['active', 'inactive', 'under_maintenance', 'retired'])],
        ]);

        $property->update([
            'operational_status' => $data['operational_status'],
            'updated_by_user_id' => $user->id,
        ]);

        $this->broadcastResourceChanged('properties', 'updated', $property->id, $workspace->id);

        return back()->with('success', __('properties.property.status_updated'));
    }

    public function destroy(Request $request, Property $property): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        $this->assertManage($user, $workspace, $property);

        $id = $property->id;
        $property->delete(); // soft — advertising history is restorable

        $this->broadcastResourceChanged('properties', 'deleted', $id, $workspace->id);

        return redirect()
            ->route('workspace.properties.index', ['workspace' => $workspace->slug])
            ->with('success', __('properties.property.deleted'));
    }

    // ── Internals ───────────────────────────────────────────────────────────

    /**
     * The property ids the actor currently owns in this workspace (the
     * ownership-history derived owner view — no permission required).
     *
     * @return Collection<int, int>
     */
    private function ownPropertyIds(User $user, Workspace $workspace): Collection
    {
        return DB::table('property_ownerships')
            ->join('owner_profiles', 'owner_profiles.id', '=', 'property_ownerships.owner_profile_id')
            ->where('owner_profiles.workspace_id', $workspace->id)
            ->where('owner_profiles.user_id', $user->id)
            ->whereNull('owner_profiles.deleted_at')
            ->where('property_ownerships.valid_from', '<=', now()->toDateString())
            ->where(fn ($q) => $q->whereNull('property_ownerships.valid_until')->orWhere('property_ownerships.valid_until', '>=', now()->toDateString()))
            ->pluck('property_ownerships.property_id');
    }

    private function assertView(User $user, Workspace $workspace, Property $property): void
    {
        $canView = $user->can('view properties') || $user->can('manage properties') || $user->can('verify properties');
        $isOwn = $this->ownPropertyIds($user, $workspace)->contains($property->id);

        // Policy first (permission + same-workspace), then the 404 pattern.
        $policy = new PropertyPolicy;
        if ($canView) {
            abort_unless($policy->view($user, $property, $workspace) || $isOwn, 404);
        } else {
            abort_unless($isOwn, 403);
        }

        $this->assertWorkspace($workspace, $property);
    }

    private function assertManage(User $user, Workspace $workspace, Property $property): void
    {
        abort_unless($user->can('manage properties'), 403);
        abort_unless((new PropertyPolicy)->manage($user, $property, $workspace), 404);

        $this->assertWorkspace($workspace, $property);
    }

    private function assertWorkspace(Workspace $workspace, Property $property): void
    {
        abort_unless((int) $property->workspace_id === (int) $workspace->id, 404);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Property $row): array
    {
        return [
            'id' => $row->id,
            'property_code' => $row->property_code,
            'name' => $row->name,
            'property_type' => ['id' => $row->propertyType->id, 'name' => $row->propertyType->name],
            'island' => ['id' => $row->island->id, 'name' => $row->island->name],
            'branch' => $row->branch->only(['id', 'name']),
            'operational_status' => $row->operational_status->value,
            'unit_count' => $row->units->count(),
            'created_at' => $row->created_at?->toISOString(),
        ];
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
