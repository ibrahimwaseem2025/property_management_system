<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Http\Controllers;

use App\Domains\Acquisition\Enums\MatchRunTrigger;
use App\Domains\Acquisition\Enums\PropertyMatchStatus;
use App\Domains\Acquisition\Exceptions\MatchmakerBlocked;
use App\Domains\Acquisition\Http\Requests\RunMatchRequest;
use App\Domains\Acquisition\Jobs\RunMatchmakerJob;
use App\Domains\Acquisition\Models\PropertyMatch;
use App\Domains\Acquisition\Policies\PropertyMatchPolicy;
use App\Domains\Branches\Services\BranchAccess;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Workspaces\Models\Workspace;
use App\Http\Controllers\Controller;
use App\Support\Concerns\BroadcastsResourceChanges;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * W1 — the STAFF match queue (the specialist's recommendation work list).
 * Branch isolation resolves through each match's LISTING branch (a match
 * owns no branch_id — UD-01 via BranchAccess). `run` dispatches the
 * established async path (RunMatchmakerJob) with the trigger fixed to
 * `manual` server-side; a MatchmakerBlocked raised on the synchronous
 * test connection maps to a friendly 422 exactly like the other domain
 * transitions (07 §9). The follow-up status endpoint is BLOCKED (no
 * service writer for PropertyMatch status — 01 §A gap 3).
 */
final class MatchController extends Controller
{
    use BroadcastsResourceChanges;

    private const PER_PAGE = 25;

    public function index(Request $request): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        abort_unless($user->can('manage matches'), 403);

        $branchAccess = app(BranchAccess::class);
        $visibleBranchIds = $branchAccess->branchIdsFor($user, $workspace->id);

        $matches = PropertyMatch::query()
            ->with([
                'clientProfile.user:id,first_name,last_name',
                'listing:id,listing_reference,title,monthly_rent,currency_code,branch_id',
                'unit:id,unit_code',
            ])
            ->when($visibleBranchIds !== null, fn (Builder $q) => $q->whereHas('listing', fn (Builder $l) => $l->whereIn('property_listings.branch_id', $visibleBranchIds)))
            ->when($request->filled('client_profile_id'), fn (Builder $q) => $q->where('client_profile_id', (int) $request->input('client_profile_id')))
            ->when($request->filled('listing_id'), fn (Builder $q) => $q->where('listing_id', (int) $request->input('listing_id')))
            ->when($request->filled('status') && PropertyMatchStatus::tryFrom((string) $request->input('status')) !== null, fn (Builder $q) => $q->where('status', PropertyMatchStatus::from((string) $request->input('status'))->value))
            ->orderByDesc('generated_at')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('Acquisition/Matches/Index', [
            'matches' => [
                'data' => collect($matches->items())->map(fn (PropertyMatch $row): array => $this->row($row)),
                'current_page' => $matches->currentPage(),
                'last_page' => $matches->lastPage(),
                'total' => $matches->total(),
                'per_page' => $matches->perPage(),
            ],
            'filters' => [
                'client_profile_id' => $request->filled('client_profile_id') ? (int) $request->input('client_profile_id') : null,
                'status' => $request->string('status')->toString() ?: null,
                'listing_id' => $request->filled('listing_id') ? (int) $request->input('listing_id') : null,
            ],
            'visible_branches' => $branchAccess->visibleBranches($user, $workspace->id),
        ]);
    }

    public function show(Request $request, PropertyMatch $propertyMatch): Response
    {
        $this->currentTenant($request);
        $user = $request->user();

        abort_unless((new PropertyMatchPolicy)->view($user, $propertyMatch), 404);

        $propertyMatch->load([
            'clientProfile.user:id,first_name,last_name',
            'listing:id,listing_reference,title,monthly_rent,currency_code,branch_id',
            'unit:id,unit_code',
            'reviewer:id,first_name,last_name',
        ]);

        return Inertia::render('Acquisition/Matches/Show', [
            'match' => $this->detail($propertyMatch),
            'can_manage' => $user->can('manage matches'),
        ]);
    }

    public function run(Request $request, RunMatchRequest $form): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        abort_unless($user->can('manage matches'), 403);

        $client = ClientProfile::query()->findOrFail((int) $form->validatedFields()['client_profile_id']);

        // UD-01: the match run rides the CLIENT's registering branch. A
        // branch-less client is outside every assignment — denied for
        // restricted staff (documented in 01 §F), never leaked.
        abort_unless(app(BranchAccess::class)->canAccess($user, $client->branch_id, (int) $workspace->id), 404);

        // The queued wrapper is the established async path; under the
        // synchronous test queue a BR-17 block (MatchmakerBlocked) surfaces
        // inline and maps to a 422 field error — never a 500.
        try {
            RunMatchmakerJob::dispatch($client, MatchRunTrigger::Manual, $user);
        } catch (MatchmakerBlocked $exception) {
            throw ValidationException::withMessages([
                'client_profile_id' => $exception->getMessage(),
            ]);
        }

        return back()->with('success', __('acquisition.matches.queued'));
    }

    // ── Row shapers (07 §6 — explicit arrays, no API Resources) ────────────

    /**
     * @return array<string, mixed>
     */
    private function row(PropertyMatch $row): array
    {
        return [
            'id' => $row->id,
            'status' => $row->status->value,
            'match_score' => $row->match_score,
            'match_source' => $row->match_source->value,
            'generated_at' => $row->generated_at->toISOString(),
            'client_profile' => [
                'id' => $row->client_profile_id,
                'user' => $row->clientProfile->user->only(['id', 'first_name', 'last_name']),
            ],
            'listing' => $row->listing->only(['id', 'listing_reference', 'title', 'monthly_rent', 'currency_code']),
            'listing_branch_id' => $row->listing->branch_id,
            'match_run_id' => $row->match_run_id,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(PropertyMatch $match): array
    {
        return [
            ...$this->row($match),
            'property_unit_id' => $match->property_unit_id,
            'unit' => $match->unit->only(['id', 'unit_code']),
            'match_reason' => $match->match_reason,
            'reviewed_by_user_id' => $match->reviewed_by_user_id,
            'reviewed_by' => $match->reviewer?->only(['id', 'first_name', 'last_name']),
        ];
    }

    private function currentTenant(Request $request): Workspace
    {
        $workspace = $request->attributes->get('workspace');

        if (! $workspace instanceof Workspace) {
            throw new InvalidArgumentException('Workspace context is required.');
        }

        return $workspace;
    }
}
