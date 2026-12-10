<?php

declare(strict_types=1);

namespace App\Domains\Profiles\Http\Controllers;

use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Client Profile management (Phase 2) — the Client / Tenant rental records:
 * contact info, demographics, rental budget and preferences.
 *
 * Access model:
 *  - List / view: `view client profiles` (Admin, Branch Manager, Staff,
 *    Receptionist) — or the client themself (their own profile page).
 *  - Manage (create for a Client-role member, edit): `manage client profiles`
 *    — or the client themself. This is the front-desk intake permission:
 *    Receptionist and Staff hold it.
 *
 * Same isolation shape as owners: not workspace-scoped rows; every route
 * asserts the profile's user is a member of the active workspace (404).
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
            ->with('clientProfile:id,user_id,phone,nationality,max_rent_budget,currency,created_at')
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
            ->through(fn (User $user): array => $this->row($user));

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
                Rule::unique('client_profiles', 'user_id'),
            ],
            ...$this->fieldRules(),
        ]);

        $profile = ClientProfile::create([
            'user_id' => (int) $data['user_id'],
            ...collect($data)->except('user_id')->all(),
        ]);

        return redirect()
            ->route('workspace.clients.show', ['workspace' => $workspace->slug, 'clientProfile' => $profile->id])
            ->with('success', __('profiles.client.created'));
    }

    public function show(Request $request, ClientProfile $clientProfile): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        $this->assertMember($clientProfile, $workspace);

        $isSelf = $user->id === $clientProfile->user_id;
        abort_unless($isSelf || $user->can('view client profiles'), 403);

        $clientProfile->load('user:id,first_name,last_name,email');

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

        $this->assertMember($clientProfile, $workspace);

        $isSelf = $user->id === $clientProfile->user_id;
        abort_unless($isSelf || $user->can('manage client profiles'), 403);

        $data = $request->validate($this->fieldRules());

        $clientProfile->update($data);

        return back()->with('success', __('profiles.client.updated'));
    }

    // ── Internals ────────────────────────────────────────────────────────────

    /**
     * Client profile field rules. All client-profile fields are non-secret
     * (no ID documents, no payout data), so one payload serves every viewer.
     *
     * @return array<string, array<int, In|string>>
     */
    private function fieldRules(): array
    {
        return [
            'phone' => ['nullable', 'string', 'max:30'],
            'alt_phone' => ['nullable', 'string', 'max:30'],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'nationality' => ['nullable', 'string', 'max:80'],
            'household_size' => ['nullable', 'integer', 'min:1', 'max:30'],
            'preferred_islands' => ['nullable', 'string', 'max:1000'],
            'min_bedrooms' => ['nullable', 'integer', 'min:0', 'max:20'],
            'max_bedrooms' => ['nullable', 'integer', 'min:0', 'max:20'],
            'furnished' => ['nullable', Rule::in(['any', 'furnished', 'unfurnished'])],
            'max_rent_budget' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'currency' => ['nullable', 'string', 'size:3'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function row(User $user): array
    {
        $profile = $user->clientProfile;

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
            'phone' => $profile->phone,
            'alt_phone' => $profile->alt_phone,
            'date_of_birth' => $profile->date_of_birth?->toDateString(),
            'nationality' => $profile->nationality,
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

    private function assertMember(ClientProfile $profile, Workspace $workspace): void
    {
        abort_unless($profile->user->belongsToWorkspace($workspace), 404);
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
