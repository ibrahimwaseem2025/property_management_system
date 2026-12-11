<?php

declare(strict_types=1);

namespace App\Domains\Profiles\Http\Controllers;

use App\Domains\Profiles\Exceptions\InvalidProfileTransition;
use App\Domains\Profiles\Models\IdentityRegistry;
use App\Domains\Profiles\Models\OwnerProfile;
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
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Owner Profile management (Phase R1) — the Property Owner identity
 * records, now workspace-scoped (AD-03) with the identity document in the
 * encrypted registry (AD-05).
 *
 * Access model (unchanged permissions, new mechanics):
 *  - List / view basic data: `view owner profiles` — or the owner themself.
 *  - Manage (create / edit / verify / suspend / delete): `manage owner
 *    profiles` — or the owner themself for edits.
 *  - Sensitive data (identity document + payout details): `view owner
 *    sensitive data` — or the owner themself. Rendered as a dedicated
 *    `sensitive` payload that is ABSENT for everyone else; every reveal
 *    writes a `sensitive_access` audit entry (actor, subject, fields —
 *    never the values).
 *
 * The ID document never touches this table: edits are written through
 * IdentityVault (normalise → HMAC → transactional find-or-create), so the
 * same person who is also a client links the SAME registry row, and a
 * duplicate document inside the workspace is rejected (BR-16).
 */
class OwnerProfileController extends Controller
{
    /** Page size for the index list. */
    private const PER_PAGE = 20;

    public function index(Request $request): Response
    {
        $workspace = $this->currentTenant($request);
        abort_unless($request->user()->can('view owner profiles'), 403);

        $teamKey = config('permission.column_names.team_foreign_key');
        $mhrTable = config('permission.table_names.model_has_roles');

        // Workspace members holding the Owner role ON THIS WORKSPACE, each
        // with (or without) their workspace-scoped profile. OwnerProfile is
        // BelongsToWorkspace — the eager-loaded relation is filtered to the
        // active workspace automatically; the explicit where keeps the
        // intent visible for central/admin callers.
        $query = $workspace->users()
            ->whereHas('roles', function (Builder $q) use ($mhrTable, $teamKey, $workspace): void {
                $q->where('roles.name', 'Owner')
                    ->where("{$mhrTable}.{$teamKey}", $workspace->id);
            })
            ->with(['ownerProfiles' => fn ($q) => $q->where('workspace_id', $workspace->id)])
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

        $owners = $query->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (User $user): array => $this->row($user, $workspace));

        return Inertia::render('Profiles/Owners/Index', [
            'owners' => $owners,
            'can_manage' => $request->user()->can('manage owner profiles'),
            'search' => $request->string('q')->toString() ?: null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        abort_unless($user->can('manage owner profiles'), 403);

        $teamKey = config('permission.column_names.team_foreign_key');
        $mhrTable = config('permission.table_names.model_has_roles');

        $data = $request->validate([
            // The target must be a member of THIS workspace holding the
            // Owner role — and must not already hold a profile here
            // (UNIQUE(workspace_id, user_id); soft-deleted rows keep their
            // place until restored).
            'user_id' => [
                'required', 'integer',
                function (string $attribute, mixed $value, \Closure $fail) use ($workspace, $mhrTable, $teamKey): void {
                    $member = $workspace->users()
                        ->whereHas('roles', function (Builder $q) use ($mhrTable, $teamKey, $workspace): void {
                            $q->where('roles.name', 'Owner')
                                ->where("{$mhrTable}.{$teamKey}", $workspace->id);
                        })
                        ->whereKey((int) $value)
                        ->exists();
                    if (! $member) {
                        $fail(__('profiles.owner.store_requires_owner_role'));
                    }
                },
                Rule::unique('owner_profiles', 'user_id')->where('workspace_id', $workspace->id),
            ],
            ...$this->fieldRules(),
        ]);

        $profile = OwnerProfile::create([
            'user_id' => (int) $data['user_id'],
            'workspace_id' => $workspace->id,
            ...collect($data)->except('user_id')->all(),
        ]);

        // Identity document → encrypted registry (write-through).
        $this->syncIdentity($request, $profile, $data);

        return redirect()
            ->route('workspace.owners.show', ['workspace' => $workspace->slug, 'ownerProfile' => $profile->id])
            ->with('success', __('profiles.owner.created'));
    }

    public function show(Request $request, OwnerProfile $ownerProfile): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        // Workspace-scoped row: a profile of another workspace 404s here.
        $this->assertInWorkspace($ownerProfile, $workspace);

        $isSelf = $user->id === $ownerProfile->user_id;
        abort_unless($isSelf || $user->can('view owner profiles'), 403);

        $canViewSensitive = $isSelf || $user->can('view owner sensitive data');

        $ownerProfile->load(['user:id,first_name,last_name,email', 'identityRegistry.issuingCountry:id,iso_code,name']);

        // Every reveal is audited — actor + subject + fields, never values.
        if ($canViewSensitive) {
            activity('sensitive_access')
                ->performedOn($ownerProfile)
                ->event('sensitive_access')
                ->withProperties([
                    'fields' => $ownerProfile->identityRegistry !== null
                        ? 'identity_document,payout_details'
                        : 'payout_details',
                    'workspace_id' => $workspace->id,
                ])
                ->log('Owner sensitive data revealed');
        }

        return Inertia::render('Profiles/Owners/Show', [
            'owner' => $this->basicPayload($ownerProfile),
            // Absent entirely for unpermitted viewers — the fields never
            // reach the client at all.
            'sensitive' => $canViewSensitive ? $this->sensitivePayload($ownerProfile) : null,
            'can_manage' => $isSelf || $user->can('manage owner profiles'),
            'can_view_sensitive' => $canViewSensitive,
            'is_self' => $isSelf,
        ]);
    }

    public function update(Request $request, OwnerProfile $ownerProfile): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        $this->assertInWorkspace($ownerProfile, $workspace);

        $isSelf = $user->id === $ownerProfile->user_id;
        abort_unless($isSelf || $user->can('manage owner profiles'), 403);

        $data = $request->validate($this->fieldRules());

        $ownerProfile->update(collect($data)->except(['id_type', 'id_number', 'id_expiry_date'])->all());

        // Identity document → encrypted registry (write-through, BR-16).
        $this->syncIdentity($request, $ownerProfile, $data);

        return back()->with('success', __('profiles.owner.updated'));
    }

    public function verify(Request $request, OwnerProfile $ownerProfile): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        abort_unless($request->user()->can('manage owner profiles'), 403);
        $this->assertInWorkspace($ownerProfile, $workspace);

        try {
            app(ProfileLifecycle::class)->verifyOwner($ownerProfile, $request->user());
        } catch (InvalidProfileTransition $e) {
            throw ValidationException::withMessages(['status' => $e->getMessage()]);
        }

        return back()->with('success', __('profiles.owner.verified'));
    }

    public function suspend(Request $request, OwnerProfile $ownerProfile): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        abort_unless($request->user()->can('manage owner profiles'), 403);
        $this->assertInWorkspace($ownerProfile, $workspace);

        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        try {
            app(ProfileLifecycle::class)->suspendOwner($ownerProfile, $data['reason'] ?? null);
        } catch (InvalidProfileTransition $e) {
            throw ValidationException::withMessages(['status' => $e->getMessage()]);
        }

        return back()->with('success', __('profiles.owner.suspended'));
    }

    public function destroy(Request $request, OwnerProfile $ownerProfile): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        abort_unless($request->user()->can('manage owner profiles'), 403);
        $this->assertInWorkspace($ownerProfile, $workspace);

        // AD-07: the row is soft-deleted (history preserved); restore is
        // manual and re-creating for the same user is blocked by
        // UNIQUE(workspace_id, user_id) until then.
        $ownerProfile->delete();

        activity('owner_profile')
            ->performedOn($ownerProfile)
            ->event('soft_deleted')
            ->log('Owner profile deleted (soft)');

        return redirect()
            ->route('workspace.owners.index', ['workspace' => $workspace->slug])
            ->with('success', __('profiles.owner.deleted'));
    }

    // ── Internals ────────────────────────────────────────────────────────

    /**
     * Identity write-through: normalise → duplicate check (BR-16) →
     * transactional find-or-create → link. Blank input leaves the identity
     * untouched; a number already registered to a DIFFERENT profile in this
     * workspace is a validation error.
     *
     * @param  array<string, mixed>  $data
     */
    private function syncIdentity(Request $request, OwnerProfile $profile, array $data): void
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
            throw ValidationException::withMessages(['id_number' => __('profiles.owner.id_number_invalid')]);
        }

        $hash = $vault->blindHash($documentType, $normalised);

        $existing = IdentityRegistry::query()
            ->where('workspace_id', $profile->workspace_id)
            ->where('document_type', $documentType)
            ->where('id_hash', $hash)
            ->first();

        if ($existing !== null && $existing->id !== $profile->identity_registry_id) {
            throw ValidationException::withMessages(['id_number' => __('profiles.owner.id_number_taken')]);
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
     * Shared field rules for store + update. Everything is nullable so a
     * partial edit never wipes untouched fields; store defaults the enums
     * (id_type / payout_method) at the DB level when not provided.
     *
     * @return array<string, array<int, In|string>>
     */
    private function fieldRules(): array
    {
        return [
            'phone' => ['nullable', 'string', 'max:30'],
            'alt_phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:255'],
            'island' => ['nullable', 'string', 'max:120'],
            'id_type' => ['nullable', Rule::in(['national_id', 'passport'])],
            'id_number' => ['nullable', 'string', 'max:60'],
            'id_expiry_date' => ['nullable', 'date'],
            'payout_method' => ['nullable', Rule::in(['bank_transfer', 'cash'])],
            'bank_name' => ['nullable', 'string', 'max:120'],
            'bank_account_number' => ['nullable', 'string', 'max:60'],
            'bank_account_holder' => ['nullable', 'string', 'max:120'],
            'payout_notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * One index row: user identity + the workspace profile's non-sensitive
     * summary (with lifecycle status).
     *
     * @return array<string, mixed>
     */
    private function row(User $user, Workspace $workspace): array
    {
        $profile = $user->ownerProfiles
            ->firstWhere('workspace_id', $workspace->id);

        return [
            // DataTable rows key on `id`; profile-less owners fall back to a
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
            'island' => $profile?->island,
            'created_at' => $profile?->created_at?->toIso8601String(),
        ];
    }

    /**
     * The non-sensitive show payload (safe for any permitted viewer).
     *
     * @return array<string, mixed>
     */
    private function basicPayload(OwnerProfile $profile): array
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
            'phone' => $profile->phone,
            'alt_phone' => $profile->alt_phone,
            'address' => $profile->address,
            'island' => $profile->island,
            'created_at' => $profile->created_at?->toIso8601String(),
        ];
    }

    /**
     * The sensitive payload — identity document (decrypted through the
     * vault; the reveal is audited by show()) + payout details (encrypted
     * casts decrypt transparently). Built fresh on every permitted request.
     *
     * @return array<string, mixed>
     */
    private function sensitivePayload(OwnerProfile $profile): array
    {
        $registry = $profile->identityRegistry;

        return [
            'id_type' => $registry?->document_type,
            'id_number' => $registry?->id_number,
            'id_expiry_date' => $registry?->expires_at?->toDateString(),
            'payout_method' => $profile->payout_method,
            'bank_name' => $profile->bank_name,
            'bank_account_number' => $profile->bank_account_number,
            'bank_account_holder' => $profile->bank_account_holder,
            'payout_notes' => $profile->payout_notes,
        ];
    }

    /**
     * Workspace scoping is a column on the row now: a foreign workspace
     * gets a 404, never a leak — no membership query involved.
     */
    private function assertInWorkspace(OwnerProfile $profile, Workspace $workspace): void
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
