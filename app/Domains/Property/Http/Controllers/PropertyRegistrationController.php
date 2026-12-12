<?php

declare(strict_types=1);

namespace App\Domains\Property\Http\Controllers;

use App\Domains\Geography\Models\Island;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Property\Enums\RegistrationStatus;
use App\Domains\Property\Exceptions\InvalidRegistrationTransition;
use App\Domains\Property\Models\PropertyRegistration;
use App\Domains\Property\Services\PropertyLifecycle;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Http\Controllers\Controller;
use App\Support\Concerns\BroadcastsResourceChanges;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Property registration management (Phase R2) — the ST-01 submission
 * workflow surface.
 *
 * Access model (roadmap R2 + the identity-based self-service carve-out):
 *  - Staff: list / view with `view properties`; lifecycle decisions need
 *    `verify properties` (review/approve/reject/request-changes); creation
 *    on behalf of an owner needs `manage properties`.
 *  - Owners (no properties permissions): create, submit, withdraw and view
 *    their OWN registrations — identified by their workspace-scoped owner
 *    profile, exactly like the R1 profile self-service. Every foreign
 *    workspace / foreign-owner row 404s by the row's own columns.
 */
class PropertyRegistrationController extends Controller
{
    use BroadcastsResourceChanges;

    /** Page size for the index list. */
    private const PER_PAGE = 20;

    public function __construct(private readonly PropertyLifecycle $lifecycle) {}

    public function index(Request $request): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        $canView = $user->can('view properties') || $user->can('manage properties') || $user->can('verify properties');

        // Owners see their own registrations without a permission; staff
        // need one of the properties permissions for the queue.
        $ownerProfile = $this->ownProfile($user, $workspace);
        abort_unless($canView || $ownerProfile !== null, 403);

        $isStaff = $canView;

        $query = PropertyRegistration::query()
            ->with(['ownerProfile.user', 'island', 'propertyType', 'branch', 'approvedProperty'])
            // Staff queue = whole workspace; owner = own submissions only.
            ->when(! $isStaff && $ownerProfile !== null, fn (Builder $q) => $q->where('owner_profile_id', $ownerProfile->id))
            ->when($request->filled('status'), fn (Builder $q) => $q->status((string) $request->string('status')))
            ->when($request->filled('branch_id'), fn (Builder $q) => $q->where('branch_id', (int) $request->input('branch_id')))
            ->when($request->string('q')->toString(), function (Builder $q, string $search): void {
                $op = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(function (Builder $w) use ($like, $op): void {
                    $w->where('proposed_name', $op, $like)
                        ->orWhere('goalhi', $op, $like)
                        ->orWhere('house_name', $op, $like);
                });
            })
            ->orderByDesc('updated_at');

        $registrations = $query->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (PropertyRegistration $row): array => $this->row($row));

        return Inertia::render('Properties/Registrations/Index', [
            'registrations' => $registrations,
            'can_manage' => $user->can('manage properties'),
            'can_verify' => $user->can('verify properties'),
            'is_owner_view' => ! $isStaff,
            'filters' => [
                'status' => $request->string('status')->toString() ?: null,
                'q' => $request->string('q')->toString() ?: null,
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        $ownerProfileId = (int) $request->input('owner_profile_id', 0);
        $ownProfile = $this->ownProfile($user, $workspace);
        $isSelf = $ownProfile !== null && $ownProfile->id === $ownerProfileId;
        abort_unless($isSelf || $user->can('manage properties'), 403);

        $data = $request->validate($this->fieldRules($workspace));

        // Owners always record themselves; staff pick the owner profile.
        $data['owner_profile_id'] = $isSelf ? $ownProfile->id : $ownerProfileId;
        // An owner cannot forge the verified-phone field: it reflects the
        // profile's verified contact (staff may adjust it for walk-ins).
        if ($isSelf) {
            $data['owner_verified_phone'] = $ownProfile->phone;
        }

        $registration = PropertyRegistration::create([
            'workspace_id' => $workspace->id,
            'status' => RegistrationStatus::Draft->value,
            ...$data,
        ]);

        // submit=true rides the store call for the owner one-shot path;
        // BR-14 is enforced inside the lifecycle (friendly 422 keyed to the
        // field the owner can act on).
        if ($request->boolean('submit')) {
            try {
                $this->lifecycle->submit($registration, $user);
            } catch (ValidationException $exception) {
                throw $exception;
            } catch (InvalidRegistrationTransition $exception) {
                throw ValidationException::withMessages([
                    'owner_profile_id' => $exception->getMessage(),
                ]);
            }
        }

        $this->broadcastResourceChanged('property_registrations', 'created', $registration->id, $workspace->id);

        return redirect()
            ->route('workspace.property-registrations.show', ['workspace' => $workspace->slug, 'propertyRegistration' => $registration->id])
            ->with('success', __('properties.registration.created'));
    }

    public function show(Request $request, PropertyRegistration $propertyRegistration): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        $this->assertAccess($user, $workspace, $propertyRegistration);

        $propertyRegistration->load(['ownerProfile.user', 'island', 'propertyType', 'branch', 'assignee', 'reviewer', 'approvedProperty']);

        return Inertia::render('Properties/Registrations/Show', [
            'registration' => [
                'id' => $propertyRegistration->id,
                'status' => $propertyRegistration->status->value,
                'proposed_name' => $propertyRegistration->proposed_name,
                'property_type' => ['id' => $propertyRegistration->propertyType->id, 'name' => $propertyRegistration->propertyType->name],
                'island' => ['id' => $propertyRegistration->island->id, 'name' => $propertyRegistration->island->name],
                'branch' => $propertyRegistration->branch?->only(['id', 'name']),
                'owner' => [
                    'id' => $propertyRegistration->ownerProfile->id,
                    // Contact details are profile-level PII — the name only;
                    // the identity document lives in the registry.
                    'name' => $propertyRegistration->ownerProfile->user?->fullName(),
                ],
                'address' => [
                    'house_name' => $propertyRegistration->house_name,
                    'plot_name' => $propertyRegistration->plot_name,
                    'goalhi' => $propertyRegistration->goalhi,
                    'address_details' => $propertyRegistration->address_details,
                ],
                'attributes' => [
                    'room_count' => $propertyRegistration->room_count,
                    'bathroom_count' => $propertyRegistration->bathroom_count !== null ? (float) $propertyRegistration->bathroom_count : null,
                    'furnished_status' => $propertyRegistration->furnished_status,
                    'target_monthly_rent' => (float) $propertyRegistration->target_monthly_rent,
                    'currency_code' => $propertyRegistration->currency_code,
                    'owner_verified_phone' => $propertyRegistration->owner_verified_phone,
                ],
                'submitted_at' => $propertyRegistration->submitted_at?->toISOString(),
                'reviewed_at' => $propertyRegistration->reviewed_at?->toISOString(),
                'rejection_reason' => $propertyRegistration->rejection_reason,
                'approved_property' => $propertyRegistration->approvedProperty?->only(['id', 'property_code', 'name']),
            ],
            'history' => $propertyRegistration->history()->orderBy('id')->get()->map(fn ($row): array => [
                'id' => $row->id,
                'old_status' => $row->old_status,
                'new_status' => $row->new_status,
                'remarks' => $row->remarks,
                'changed_by' => $row->changer?->fullName(),
                'created_at' => $row->created_at?->toISOString(),
            ])->all(),
            'can' => [
                'manage' => $user->can('manage properties'),
                'verify' => $user->can('verify properties'),
                'own' => $this->ownProfile($user, $workspace)?->id === $propertyRegistration->owner_profile_id,
            ],
        ]);
    }

    public function update(Request $request, PropertyRegistration $propertyRegistration): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        $this->assertAccess($user, $workspace, $propertyRegistration, manage: true);

        // Editable content states: drafts and revision rounds only — a
        // submitted/under_review form is frozen evidence.
        abort_unless(in_array($propertyRegistration->status->value, [RegistrationStatus::Draft->value, RegistrationStatus::ChangesRequested->value], true), 422);

        $data = $request->validate($this->fieldRules($workspace, $propertyRegistration));

        // Owners cannot re-target the registration to another profile.
        unset($data['owner_profile_id']);

        $propertyRegistration->update($data);

        $this->broadcastResourceChanged('property_registrations', 'updated', $propertyRegistration->id, $workspace->id);

        return back()->with('success', __('properties.registration.updated'));
    }

    public function submit(Request $request, PropertyRegistration $propertyRegistration): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        $this->assertAccess($user, $workspace, $propertyRegistration, own: true);

        try {
            $this->lifecycle->submit($propertyRegistration, $user);
        } catch (InvalidRegistrationTransition|ValidationException $exception) {
            throw $this->friendly($exception);
        }

        $this->broadcastResourceChanged('property_registrations', 'updated', $propertyRegistration->id, $workspace->id);

        return back()->with('success', __('properties.registration.submitted'));
    }

    public function review(Request $request, PropertyRegistration $propertyRegistration): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        abort_unless($request->user()->can('verify properties'), 403);
        $this->assertWorkspace($workspace, $propertyRegistration);

        try {
            $this->lifecycle->review($propertyRegistration, $request->user());
        } catch (InvalidRegistrationTransition $exception) {
            throw $this->friendly($exception);
        }

        $this->broadcastResourceChanged('property_registrations', 'updated', $propertyRegistration->id, $workspace->id);

        return back()->with('success', __('properties.registration.under_review'));
    }

    public function approve(Request $request, PropertyRegistration $propertyRegistration): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        abort_unless($request->user()->can('verify properties'), 403);
        $this->assertWorkspace($workspace, $propertyRegistration);

        try {
            $property = $this->lifecycle->approve($propertyRegistration, $request->user());
        } catch (InvalidRegistrationTransition|ValidationException $exception) {
            throw $this->friendly($exception);
        }

        $this->broadcastResourceChanged('property_registrations', 'updated', $propertyRegistration->id, $workspace->id);
        $this->broadcastResourceChanged('properties', 'created', $property->id, $workspace->id);

        return redirect()
            ->route('workspace.properties.show', ['workspace' => $workspace->slug, 'property' => $property->id])
            ->with('success', __('properties.registration.approved', ['code' => $property->property_code]));
    }

    public function reject(Request $request, PropertyRegistration $propertyRegistration): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        abort_unless($request->user()->can('verify properties'), 403);
        $this->assertWorkspace($workspace, $propertyRegistration);

        try {
            $this->lifecycle->reject($propertyRegistration, $request->user(), (string) $request->input('reason', ''));
        } catch (InvalidRegistrationTransition|ValidationException $exception) {
            throw $this->friendly($exception);
        }

        $this->broadcastResourceChanged('property_registrations', 'updated', $propertyRegistration->id, $workspace->id);

        return back()->with('success', __('properties.registration.rejected'));
    }

    public function requestChanges(Request $request, PropertyRegistration $propertyRegistration): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        abort_unless($request->user()->can('verify properties'), 403);
        $this->assertWorkspace($workspace, $propertyRegistration);

        $remarks = $request->validate(['remarks' => ['required', 'string', 'max:2000']]);

        try {
            $this->lifecycle->requestChanges($propertyRegistration, $request->user(), $remarks['remarks']);
        } catch (InvalidRegistrationTransition $exception) {
            throw $this->friendly($exception);
        }

        $this->broadcastResourceChanged('property_registrations', 'updated', $propertyRegistration->id, $workspace->id);

        return back()->with('success', __('properties.registration.changes_requested'));
    }

    public function withdraw(Request $request, PropertyRegistration $propertyRegistration): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        $this->assertAccess($user, $workspace, $propertyRegistration, own: true);

        try {
            $this->lifecycle->withdraw($propertyRegistration, $request->user());
        } catch (InvalidRegistrationTransition $exception) {
            throw $this->friendly($exception);
        }

        $this->broadcastResourceChanged('property_registrations', 'updated', $propertyRegistration->id, $workspace->id);

        return back()->with('success', __('properties.registration.withdrawn'));
    }

    public function destroy(Request $request, PropertyRegistration $propertyRegistration): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        $this->assertAccess($user, $workspace, $propertyRegistration, manage: true, own: true);

        // Only drafts are deletable; anything submitted is workflow evidence.
        abort_unless($propertyRegistration->status === RegistrationStatus::Draft, 422);

        $id = $propertyRegistration->id;
        $propertyRegistration->delete();

        $this->broadcastResourceChanged('property_registrations', 'deleted', $id, $workspace->id);

        return redirect()
            ->route('workspace.property-registrations.index', ['workspace' => $workspace->slug])
            ->with('success', __('properties.registration.deleted'));
    }

    // ── Internals ───────────────────────────────────────────────────────────

    /**
     * Field validation shared by store/update.
     *
     * @return array<string, array<int, mixed>>
     */
    private function fieldRules(Workspace $workspace, ?PropertyRegistration $existing = null): array
    {
        return [
            'owner_profile_id' => [
                'required', 'integer',
                // Composite-FK safe: the profile must belong to THIS workspace.
                Rule::exists('owner_profiles', 'id')->where('workspace_id', $workspace->id),
            ],
            'property_type_id' => ['required', 'integer', Rule::exists('property_types', 'id')],
            'island_id' => ['required', 'integer', Rule::exists('islands', 'id')],
            'local_area_id' => ['nullable', 'integer', Rule::exists('local_areas', 'id')],
            'branch_id' => [
                'nullable', 'integer',
                Rule::exists('branches', 'id')->where('workspace_id', $workspace->id),
            ],
            'proposed_name' => ['nullable', 'string', 'max:180'],
            'house_name' => ['nullable', 'string', 'max:150'],
            'plot_name' => ['nullable', 'string', 'max:150'],
            'goalhi' => ['nullable', 'string', 'max:150'],
            'address_details' => ['nullable', 'string', 'max:2000'],
            'room_count' => ['required', 'integer', 'min:1', 'max:200'],
            'bathroom_count' => ['nullable', 'numeric', 'min:0', 'max:99.5'],
            'furnished_status' => ['required', Rule::in(['unfurnished', 'semi_furnished', 'furnished'])],
            'target_monthly_rent' => ['required', 'numeric', 'min:0', 'max:9999999999.99'],
            'currency_code' => ['required', 'string', 'size:3'],
            'owner_verified_phone' => ['nullable', 'string', 'max:30'],
        ];
    }

    /**
     * The actor's own workspace-scoped owner profile (the identity-based
     * self-service key — no properties permission required).
     */
    private function ownProfile(User $user, Workspace $workspace): ?OwnerProfile
    {
        return OwnerProfile::query()
            ->where('workspace_id', $workspace->id)
            ->where('user_id', $user->id)
            ->first();
    }

    /**
     * View access: staff with `view properties`, or the registration's own
     * owner. Manage access additionally requires `manage properties` — an
     * owner edits their own drafts/revision rounds without it.
     */
    private function assertAccess(
        User $user,
        Workspace $workspace,
        PropertyRegistration $registration,
        bool $manage = false,
        bool $own = false,
    ): void {
        $canView = $user->can('view properties') || $user->can('manage properties') || $user->can('verify properties');
        $isOwn = $this->ownProfile($user, $workspace)?->id === $registration->owner_profile_id;

        if ($manage && ! ($user->can('manage properties') || $isOwn)) {
            abort(403);
        }

        // Neither staff-permitted nor the owner themself: the row's
        // existence is not confirmable — 404, not 403 (no leak).
        abort_unless($canView || $isOwn, 404);

        $this->assertWorkspace($workspace, $registration);
    }

    /**
     * The assertBelongs 404 pattern: a foreign workspace's registration
     * does not exist for this actor (no 403 that would confirm existence).
     */
    private function assertWorkspace(Workspace $workspace, PropertyRegistration $registration): void
    {
        abort_unless((int) $registration->workspace_id === (int) $workspace->id, 404);
    }

    /**
     * Lifecycle exceptions → user-facing 422s with the message intact
     * (BR-14/BR-20 guidance) instead of a raw exception page.
     */
    private function friendly(InvalidRegistrationTransition|ValidationException $exception): ValidationException
    {
        if ($exception instanceof ValidationException) {
            return $exception;
        }

        return ValidationException::withMessages([
            'transition' => $exception->getMessage(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(PropertyRegistration $row): array
    {
        return [
            'id' => $row->id,
            'status' => $row->status->value,
            'proposed_name' => $row->proposed_name,
            'owner' => ['id' => $row->ownerProfile->id, 'name' => $row->ownerProfile->user?->fullName()],
            'island' => ['id' => $row->island->id, 'name' => $row->island->name],
            'property_type' => ['id' => $row->propertyType->id, 'name' => $row->propertyType->name],
            'branch' => $row->branch?->only(['id', 'name']),
            'room_count' => $row->room_count,
            'furnished_status' => $row->furnished_status,
            'target_monthly_rent' => (float) $row->target_monthly_rent,
            'currency_code' => $row->currency_code,
            'submitted_at' => $row->submitted_at?->toISOString(),
            'approved_property' => $row->approvedProperty?->only(['id', 'property_code']),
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
