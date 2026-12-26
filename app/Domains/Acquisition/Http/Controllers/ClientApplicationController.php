<?php

declare(strict_types=1);

namespace App\Domains\Acquisition\Http\Controllers;

use App\Domains\Acquisition\Enums\ApplicationSource;
use App\Domains\Acquisition\Http\Requests\StoreApplicationRequest;
use App\Domains\Acquisition\Http\Requests\WithdrawApplicationRequest;
use App\Domains\Acquisition\Models\RentalApplication;
use App\Domains\Acquisition\Policies\RentalApplicationPolicy;
use App\Domains\Acquisition\Services\ApplicationLifecycle;
use App\Domains\Listings\Models\PropertyListing;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Http\Controllers\Controller;
use App\Support\Concerns\BroadcastsResourceChanges;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * W1 — the authenticated CLIENT portal surface over the applicant's OWN
 * applications (client-user-stories §5.3). Identity-based throughout: the
 * applicant is ALWAYS the authenticated user's workspace-scoped client
 * profile ($user->clientProfileIn($workspace)); a client_profile_id is
 * never accepted from the payload, and the follow-up machinery (assignee,
 * reviewer, branch internals) never crosses the boundary.
 *
 * The submit gates (BR-32/BR-33, live listing, term bounds) stay in
 * ApplicationLifecycle; withdrawal rides the identity policy + BR-36.
 */
final class ClientApplicationController extends Controller
{
    use BroadcastsResourceChanges;

    private const PER_PAGE = 20;

    public function index(Request $request): Response
    {
        $workspace = $this->currentTenant($request);
        $profile = $this->currentProfile($request->user(), $workspace);

        $applications = RentalApplication::query()
            ->with(['listing:id,listing_reference,title'])
            ->when($profile !== null, fn ($q) => $q->where('client_profile_id', $profile->id), fn ($q) => $q->whereRaw('1 = 0'))
            ->orderByDesc('created_at')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('Acquisition/Applications/ClientIndex', [
            'applications' => [
                'data' => collect($applications->items())->map(fn (RentalApplication $row): array => $this->present($row)),
                'current_page' => $applications->currentPage(),
                'last_page' => $applications->lastPage(),
                'total' => $applications->total(),
                'per_page' => $applications->perPage(),
            ],
        ]);
    }

    public function store(Request $request, StoreApplicationRequest $form, ApplicationLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();
        $profile = $this->currentProfile($user, $workspace);

        if ($profile === null) {
            // Identity path: without the actor's own workspace-scoped client
            // profile there is no applicant — a friendly 422, never a 500.
            throw ValidationException::withMessages([
                'client_profile_id' => __('acquisition.application.client_missing'),
            ]);
        }

        $data = $form->validatedFields();
        $listing = PropertyListing::query()->findOrFail((int) $data['listing_id']);

        $application = $lifecycle->submit($listing, $profile, [
            // The portal FORCES its own source; a client-supplied `source`
            // (or any other profile id) is ignored by design (01 §D).
            'source' => ApplicationSource::ClientPortal->value,
            'requestedStartDate' => $data['requested_start_date'],
            'requestedDurationMonths' => $data['requested_duration_months'],
            'offeredMonthlyRent' => $data['offered_monthly_rent'] ?? null,
            'message' => $data['message'] ?? null,
        ]);

        $this->broadcastResourceChanged('applications', 'created', $application->id, $application->workspace_id);

        return back()->with('success', __('acquisition.application.submitted'));
    }

    public function show(Request $request, RentalApplication $rentalApplication): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        // Identity gate: another client's application is a 404, never a
        // 403 leak (07 §4/§8).
        abort_unless((new RentalApplicationPolicy)->viewOwn($user, $rentalApplication, $workspace), 404);

        $rentalApplication->load(['listing:id,listing_reference,title,monthly_rent,currency_code']);

        return Inertia::render('Acquisition/Applications/ClientShow', [
            'application' => $this->present($rentalApplication),
        ]);
    }

    public function withdraw(Request $request, RentalApplication $rentalApplication, WithdrawApplicationRequest $form, ApplicationLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        abort_unless((new RentalApplicationPolicy)->withdrawOwn($user, $rentalApplication, $workspace), 404);

        $reason = $form->validatedFields()['reason'] ?? null;

        $lifecycle->withdraw($rentalApplication, $user, $reason === null ? null : (string) $reason);

        $this->broadcastResourceChanged('applications', 'updated', $rentalApplication->id, $rentalApplication->workspace_id);

        return back()->with('success', __('acquisition.application.withdrawn'));
    }

    // ── Internals ───────────────────────────────────────────────────────────

    /**
     * The applicant's own fields ONLY (01 §F ClientApplicationRow):
     * excluded — assignee identity, reviewer identity, status history
     * actor rows, branch internals, other clients' data. The applicant-
     * visible `decision_reason` stays.
     *
     * @return array<string, mixed>
     */
    private function present(RentalApplication $application): array
    {
        return [
            'id' => $application->id,
            'application_reference' => $application->application_reference,
            'status' => $application->status->value,
            'source' => $application->source->value,
            'requested_start_date' => $application->requested_start_date->toDateString(),
            'requested_duration_months' => $application->requested_duration_months,
            'offered_monthly_rent' => $application->offered_monthly_rent,
            'currency_code' => $application->currency_code,
            'message' => $application->message,
            'decision_reason' => $application->decision_reason,
            'submitted_at' => $application->submitted_at->toISOString(),
            'listing' => $application->listing->only(['id', 'listing_reference', 'title', 'monthly_rent', 'currency_code']),
        ];
    }

    private function currentProfile(User $user, Workspace $workspace): ?ClientProfile
    {
        return $user->clientProfileIn($workspace);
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
