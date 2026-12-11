<?php

declare(strict_types=1);

namespace App\Domains\Profiles\Http\Controllers;

use App\Domains\Profiles\Exceptions\InvalidProfileTransition;
use App\Domains\Profiles\Models\ClientPreference;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Profiles\Models\IdentityRegistry;
use App\Domains\Profiles\Services\IdentityVault;
use App\Domains\Profiles\Services\ProfileLifecycle;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Client Profile management (Phase R1) — the Client / Tenant rental
 * records, workspace-scoped like the owner profiles (AD-03) with the
 * identity document in the encrypted registry (AD-05).
 *
 * Access model (unchanged permissions, new mechanics):
 *  - List / view: `view client profiles` — or the client themself.
 *  - Manage (create/edit/verify/block): `manage client profiles` — or the
 *    client themself. This is the front-desk intake permission:
 *    Receptionist and Staff hold it. A staff-side update stamps the
 *    managed-by relationship (AR-33).
 *  - Every client-profile creation provisions the default preference row
 *    (one per client — partial unique index); updates sync the snapshot
 *    fields into it, so the R4 matching input never drifts.
 *
 * The ID document never touches this table: edits are written through
 * IdentityVault — same-document duplicates in the workspace are rejected
 * (BR-16); the same person who is also an owner links the SAME row.
 */
class ClientProfileController extends Controller
{
    /** Page size for the index list. */
    private const PER_PAGE = 20;

    public function index(Request $request): Response
    {
        $workspace = $this->currentTenant($request);
        abort_unless($request->user()->can('view client profiles'), 403);

        $teamKey = config('permission.column_names.team_foreign_key');
        $mhrTable = config('permission.table_names.model_has_roles');

        $query = $workspace->users()
            ->whereHas('roles', function (Builder $q) use ($mhrTable, $teamKey, $workspace): void {
                $q->where('roles.name', 'Client')
                    ->where("{$mhrTable}.{$teamKey}", $workspace->id);
            })
            ->with(['clientProfiles' => fn ($q) => $q->where('workspace_id', $workspace->id)])
            ->when($request->string('q')->toString(), function (Builder $q, string $search): void {
                $op = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(function (Builder $w) use ($like, $op): void {
                    $w->where('users.first_name', $op, $like)
                        ->orWhere('users.last_name', $op, $like)
                        ->orWhere('users.email', $op, $like);
                });
            })
            ->orderBy('users.first_name')
            ->orderBy('users.last_name');

        $clients = $query->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (User $user): array => $this->row($user, $workspace));

        return Inertia::render('Profiles/Clients/Index', [
            'clients' => $clients,
            'can_manage' => $request->user()->can('manage client profiles'),
            'search' => $request->string('q')->toString() ?: null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        abort_unless($request->user()->can('manage client profiles'), 403);

        $teamKey = config('permission.column_names.team_foreign_key');
        $mhrTable = config('permission.table_names.model_has_roles');

        $data = $request->validate([
            'user_id' => [
                'required', 'integer',
                function (string $attribute, mixed $value, \Closure $fail) use ($workspace, $mhrTable, $teamKey): void {
                    $member = $workspace->users()
                        ->whereHas('roles', function (Builder $q) use ($mhrTable, $teamKey, $workspace): void {
                            $q->where('roles.name', 'Client')
                                ->where("{$mhrTable}.{$teamKey}", $workspace->id);
                        })
                        ->whereKey((int) $value)
                        ->exists();
                    if (! $member) {
                        $fail(__('profiles.client.store_requires_client_role'));
                    }
                },
                Rule::unique('client_profiles', 'user_id')->where('workspace_id', $workspace->id),
            ],
            ...$this->fieldRules(),
        ]);

        $profile = ClientProfile::create([
            'user_id' => (int) $data['user_id'],
            'workspace_id' => $workspace->id,
            ...collect($data)->except('user_id')->all(),
        ]);

        // Identity document → encrypted registry (write-through).
        $this->syncIdentity($request, $profile, $data);

        // The default preference row — the invariant is one per client.
        $this->syncDefaultPreference($profile, $data);

        return redirect()
            ->route('workspace.clients.show', ['workspace' => $workspace->slug, 'clientProfile' => $profile->id])
            ->with('success', __('profiles.client.created'));
    }

    public function show(Request $request, ClientProfile $clientProfile): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        $this->assertInWorkspace($clientProfile, $workspace);

        $isSelf = $user->id === $clientProfile->user_id;
        abort_unless($isSelf || $user->can('view client profiles'), 403);

        $clientProfile->load(['user:id,first_name,last_name,email', 'manager:id,first_name,last_name', 'identityRegistry']);

        return Inertia::render('Profiles/Clients/Show', [
            'client' => $this->payload($clientProfile),
            'can_manage' => $isSelf || $user->can('manage client profiles'),
            'is_self' => $isSelf,
        ]);
    }

    public function update(Request $request, ClientProfile $clientProfile): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        $this->assertInWorkspace($clientProfile, $workspace);

        $isSelf = $user->id === $clientProfile->user_id;
        abort_unless($isSelf || $user->can('manage client profiles'), 403);

        $data = $request->validate($this->fieldRules());

        $clientProfile->update(collect($data)->except(['id_type', 'id_number', 'id_expiry_date'])->all());

        // AR-33: a staff-side update stamps the managing staff relationship.
        if (! $isSelf) {
            $clientProfile->forceFill(['managed_by_user_id' => $user->id])->save();
        }

        // Identity document → encrypted registry (write-through, BR-16).
        $this->syncIdentity($request, $clientProfile, $data);

        // Keep the default preference row in step with the snapshot fields.
        $this->syncDefaultPreference($clientProfile, $data);

        return back()->with('success', __('profiles.client.updated'));
    }

    public function verify(Request $request, ClientProfile $clientProfile): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        abort_unless($request->user()->can('manage client profiles'), 403);
        $this->assertInWorkspace($clientProfile, $workspace);

        try {
            app(ProfileLifecycle::class)->verifyClient($clientProfile, $request->user());
        } catch (InvalidProfileTransition $e) {
            throw ValidationException::withMessages(['status' => $e->getMessage()]);
        }

        return back()->with('success', __('profiles.client.verified'));
    }

    public function block(Request $request, ClientProfile $clientProfile): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        abort_unless($request->user()->can('manage client profiles'), 403);
        $this->assertInWorkspace($clientProfile, $workspace);

        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        try {
            app(ProfileLifecycle::class)->blockClient($clientProfile, $data['reason'] ?? null);
        } catch (InvalidProfileTransition $e) {
            throw ValidationException::withMessages(['status' => $e->getMessage()]);
        }

        return back()->with('success', __('profiles.client.blocked'));
    }

    public function destroy(Request $request, ClientProfile $clientProfile): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        abort_unless($request->user()->can('manage client profiles'), 403);
        $this->assertInWorkspace($clientProfile, $workspace);

        // AD-07: soft delete; UNIQUE(workspace_id, user_id) keeps the slot
        // until the row is restored.
        $clientProfile->delete();

        activity('client_profile')
            ->performedOn($clientProfile)
            ->event('soft_deleted')
            ->log('Client profile deleted (soft)');

        return redirect()
            ->route('workspace.clients.index', ['workspace' => $workspace->slug])
            ->with('success', __('profiles.client.deleted'));
    }

    // ── Internals ────────────────────────────────────────────────────────

    /**
     * Identity write-through — identical contract to the owner controller.
     *
     * @param  array<string, mixed>  $data
     */
    private function syncIdentity(Request $request, ClientProfile $profile, array $data): void
    {
        $raw = $data['id_number'] ?? null;

        if (! is_string($raw) || trim($raw) === '') {
            return;
        }

        $vault = app(IdentityVault::class);
        $documentType = is_string($data['id_type'] ?? null) && $data['id_type'] !== ''
            ? $data['id_type']
            : 'national_id';

        try {
            $normalised = $vault->normalise($raw);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['id_number' => __('profiles.client.id_number_invalid')]);
        }

        $hash = $vault->blindHash($documentType, $normalised);

        $existing = IdentityRegistry::query()
            ->where('workspace_id', $profile->workspace_id)
            ->where('document_type', $documentType)
            ->where('id_hash', $hash)
            ->first();

        if ($existing !== null && $existing->id !== $profile->identity_registry_id) {
            throw ValidationException::withMessages(['id_number' => __('profiles.client.id_number_taken')]);
        }

        $registry = $vault->findOrCreate(
            $profile->workspace_id,
            $documentType,
            $raw,
            ['expires_at' => $data['id_expiry_date'] ?? null],
            $request->user()->id,
        );

        $profile->linkIdentity($registry);
    }

    /**
     * Provision / refresh the client's default preference row from the
     * snapshot fields. One default row per client is enforced by the
     * partial unique index; a soft-reverse for empty inputs keeps the row
     * in sync without deleting it.
     *
     * @param  array<string, mixed>  $data
     */
    private function syncDefaultPreference(ClientProfile $profile, array $data): void
    {
        $attributes = [
            'min_bedrooms' => $data['min_bedrooms'] ?? null,
            'max_bedrooms' => $data['max_bedrooms'] ?? null,
            'min_budget' => null,
            'max_budget' => $data['max_rent_budget'] ?? null,
            'currency' => $data['currency'] ?? $profile->currency ?? 'MVR',
            'furnished_preference' => $data['furnished'] ?? $profile->furnished ?? 'any',
        ];

        $default = ClientPreference::query()->where('client_profile_id', $profile->id)->where('is_default', true)->first();

        if ($default === null) {
            ClientPreference::create(array_merge([
                'workspace_id' => $profile->workspace_id,
                'client_profile_id' => $profile->id,
                'preference_name' => null,
                'is_default' => true,
            ], $attributes));

            return;
        }

        $default->fill($attributes)->save();
    }

    /**
     * @return array<string, array<int, Exists|In|string>>
     */
    private function fieldRules(): array
    {
        return [
            'phone' => ['nullable', 'string', 'max:30'],
            'alt_phone' => ['nullable', 'string', 'max:30'],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'nationality' => ['nullable', 'string', 'max:80'],
            'nationality_country_id' => ['nullable', 'integer', Rule::exists('countries', 'id')],
            'household_size' => ['nullable', 'integer', 'min:1', 'max:30'],
            'preferred_islands' => ['nullable', 'string', 'max:1000'],
            'min_bedrooms' => ['nullable', 'integer', 'min:0', 'max:20'],
            'max_bedrooms' => ['nullable', 'integer', 'min:0', 'max:20'],
            'furnished' => ['nullable', Rule::in(['any', 'furnished', 'unfurnished'])],
            'max_rent_budget' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'currency' => ['nullable', 'string', 'size:3'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'id_type' => ['nullable', Rule::in(['national_id', 'passport'])],
            'id_number' => ['nullable', 'string', 'max:60'],
            'id_expiry_date' => ['nullable', 'date'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function row(User $user, Workspace $workspace): array
    {
        $profile = $user->clientProfiles
            ->firstWhere('workspace_id', $workspace->id);

        return [
            // DataTable rows key on `id`; profile-less clients fall back to a
            // user-derived key (they have no detail link anyway).
            'id' => data_get($profile, 'id') ?? "user-{$user->id}",
            'user' => [
                'id' => $user->id,
                'name' => $user->fullName(),
                'email' => $user->email,
            ],
            'profile_id' => $profile?->id,
            'status' => $profile?->status->value,
            'verified_at' => $profile?->verified_at?->toIso8601String(),
            'phone' => $profile?->phone,
            'nationality' => $profile?->nationality,
            'budget' => $profile !== null ? [
                // Keep the DB's decimal string ("15000.50") — floats lose the
                // trailing zero and money should round-trip exactly.
                'max_rent_budget' => $profile->max_rent_budget,
                'currency' => $profile->currency,
            ] : null,
            'created_at' => $profile?->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(ClientProfile $profile): array
    {
        return [
            'id' => $profile->id,
            'user' => [
                'id' => $profile->user->id,
                'name' => $profile->user->fullName(),
                'email' => $profile->user->email,
            ],
            'status' => $profile->status->value,
            'verified_at' => $profile->verified_at?->toIso8601String(),
            'phone_verified' => $profile->phone_verified_at !== null,
            'managed_by' => $profile->manager !== null ? $profile->manager->fullName() : null,
            'identity' => $profile->identityRegistry !== null ? [
                'document_type' => $profile->identityRegistry->document_type,
                'masked_number' => $profile->identityRegistry->masked_number,
            ] : null,
            'phone' => $profile->phone,
            'alt_phone' => $profile->alt_phone,
            'date_of_birth' => $profile->date_of_birth?->toDateString(),
            'nationality' => $profile->nationality,
            'nationality_country' => $profile->nationalityCountry?->name,
            'household_size' => $profile->household_size,
            'preferred_islands' => $profile->preferred_islands,
            'min_bedrooms' => $profile->min_bedrooms,
            'max_bedrooms' => $profile->max_bedrooms,
            'furnished' => $profile->furnished,
            // Decimal string straight from the cast ("18000.00") — exact
            // money round-trips.
            'max_rent_budget' => $profile->max_rent_budget,
            'currency' => $profile->currency,
            'notes' => $profile->notes,
            'created_at' => $profile->created_at?->toIso8601String(),
        ];
    }

    /**
     * Workspace scoping is a column on the row now: a foreign workspace
     * gets a 404, never a leak.
     */
    private function assertInWorkspace(ClientProfile $profile, Workspace $workspace): void
    {
        abort_unless($profile->workspace_id === $workspace->id, 404);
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
