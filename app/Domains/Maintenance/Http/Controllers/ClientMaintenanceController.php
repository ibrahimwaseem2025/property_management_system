<?php

declare(strict_types=1);

namespace App\Domains\Maintenance\Http\Controllers;

use App\Domains\Maintenance\Exceptions\InvalidMaintenanceTransition;
use App\Domains\Maintenance\Exceptions\MaintenanceNotReportable;
use App\Domains\Maintenance\Exceptions\MaintenanceReporterNotAllowed;
use App\Domains\Maintenance\Http\Requests\ReopenMaintenanceRequest;
use App\Domains\Maintenance\Http\Requests\StoreMaintenanceRequest;
use App\Domains\Maintenance\Models\MaintenanceRequest;
use App\Domains\Maintenance\Models\MaintenanceStatusHistory;
use App\Domains\Maintenance\Models\MaintenanceUpdate;
use App\Domains\Maintenance\Policies\MaintenanceRequestPolicy;
use App\Domains\Maintenance\Services\MaintenanceLifecycle;
use App\Domains\Property\Models\Property;
use App\Domains\Users\Models\User;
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
 * W5 — the PORTAL maintenance surface (BR-80 identity self-service, no
 * maintenance permission involved): own-request list/show/submit/close/
 * reopen. Every row read is gated by `MaintenanceRequestPolicy::viewOwn`
 * (the reporter, the property's current owner, or the active-lease
 * client — isPortalParty).
 *
 * BR-82 privacy: portal payloads use `MaintenanceRequest::updatesFor()`
 * with the audience derived from the actor's portal role (`owner` for a
 * current ownership, `client` for the active lease / reporter fallback) —
 * internal updates, costs, vendor data, assignee identity and the
 * `is_*_visible` machinery NEVER appear here, and a request whose
 * audience flag is off is hidden from the index and a 404 on show.
 *
 * OPEN caveat (plan §B): `MaintenanceLifecycle::reopen` does NOT assert
 * the actor role. This controller closes the gap at the HTTP boundary —
 * portal reopen is identity-only (`viewOwn` AND an explicit
 * `isPortalParty` check; a super-admin who is not a party gets a 404 and
 * must use the staff `manage maintenance` lane). The service-level actor
 * assertion remains a reported gap.
 */
final class ClientMaintenanceController extends Controller
{
    use BroadcastsResourceChanges;

    private const PER_PAGE = 20;

    public function index(Request $request): Response
    {
        $workspace = $this->currentTenant($request);
        $user = $request->user();

        $maintenanceRequests = MaintenanceRequest::query()
            ->with(['property:id,property_code,name'])
            ->where(function (Builder $q) use ($user, $workspace): void {
                $this->partyScope($q, $user, $workspace);
            })
            ->orderByDesc('created_at')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('Maintenance/ClientIndex', [
            'requests' => [
                'data' => collect($maintenanceRequests->items())->map(fn (MaintenanceRequest $row): array => $this->clientRow($row)),
                'current_page' => $maintenanceRequests->currentPage(),
                'last_page' => $maintenanceRequests->lastPage(),
                'total' => $maintenanceRequests->total(),
                'per_page' => $maintenanceRequests->perPage(),
            ],
        ]);
    }

    public function store(StoreMaintenanceRequest $form, MaintenanceLifecycle $lifecycle): RedirectResponse
    {
        $workspace = $this->currentTenant($form);
        $user = $form->user();

        $property = Property::query()
            ->where('workspace_id', $workspace->id)
            ->whereKey((int) $form->validated('property_id'))
            ->first();
        abort_unless($property !== null, 404);

        // BR-80/BR-81 stay in the service: reporter eligibility (client
        // with an active lease / current owner) and branch derivation. A
        // portal actor with no relationship to the property is a 422.
        $maintenanceRequest = $this->runSubmission(fn (): MaintenanceRequest => $lifecycle->submit($property, $user, [
            'category' => (string) $form->validated('category'),
            'priority' => $form->validated('priority') ?? 'normal',
            'title' => (string) $form->validated('title'),
            'description' => (string) $form->validated('description'),
        ]));

        $this->broadcastResourceChanged('maintenance', 'created', $maintenanceRequest->id, $maintenanceRequest->workspace_id);

        return back()->with('success', __('maintenance.created'));
    }

    public function show(Request $request, MaintenanceRequest $maintenanceRequest): Response
    {
        $this->currentTenant($request);
        $user = $request->user();

        abort_unless((new MaintenanceRequestPolicy)->viewOwn($user, $maintenanceRequest), 404);

        $maintenanceRequest->load(['property', 'lease.clientProfile', 'statusHistory']);

        // BR-82: the audience flag hides the whole request from its
        // audience — updatesFor() would return an empty timeline, but the
        // row itself must not be readable either.
        $audience = $this->audienceFor($user, $maintenanceRequest);
        if ($audience === 'owner' && ! $maintenanceRequest->is_owner_visible) {
            abort(404);
        }

        if ($audience === 'client' && ! $maintenanceRequest->is_client_visible) {
            abort(404);
        }

        $detail = $this->clientRow($maintenanceRequest);

        if (in_array($maintenanceRequest->status->value, ['resolved', 'closed'], true)) {
            $detail['resolution_notes'] = $maintenanceRequest->resolution_notes;
        }

        return Inertia::render('Maintenance/ClientShow', [
            'request' => $detail,
            // Audience-filtered (public-only, empty when the flag is off) —
            // no author identity, no visibility field, no internal rows.
            'updates' => $maintenanceRequest->updatesFor($audience)->map(fn (MaintenanceUpdate $update): array => [
                'id' => $update->id,
                'body' => $update->body,
                'from_status' => $update->from_status,
                'to_status' => $update->to_status,
                'created_at' => $update->created_at?->toISOString(),
            ])->all(),
            'status_history' => $maintenanceRequest->statusHistory->map(fn (MaintenanceStatusHistory $history): array => [
                'from_status' => $history->old_status,
                'to_status' => $history->new_status,
                'created_at' => $history->created_at?->toISOString(),
            ])->all(),
        ]);
    }

    public function close(Request $form, MaintenanceRequest $maintenanceRequest, MaintenanceLifecycle $lifecycle): RedirectResponse
    {
        $this->currentTenant($form);
        $user = $form->user();

        abort_unless((new MaintenanceRequestPolicy)->viewOwn($user, $maintenanceRequest), 404);

        // The service additionally requires the reporter or managing staff
        // (UC-17): a non-reporter party gets a 422, not a 500.
        try {
            $lifecycle->close($maintenanceRequest, $user);
        } catch (InvalidMaintenanceTransition|MaintenanceNotReportable $exception) {
            throw ValidationException::withMessages(['status' => $exception->getMessage()]);
        }

        $this->broadcastResourceChanged('maintenance', 'updated', $maintenanceRequest->id, $maintenanceRequest->workspace_id);

        return back()->with('success', __('maintenance.closed'));
    }

    /**
     * OPEN caveat enforcement (plan §B): the service's `reopen` does not
     * assert the actor role, so the controller restricts the portal lane
     * to the request's portal parties — `viewOwn` (identity policy) AND an
     * explicit `isPortalParty` check, denying everyone else with a 404.
     * A super-admin who is not a party is denied here too; the staff
     * `manage maintenance` reopen route is the staff lane.
     */
    public function reopen(ReopenMaintenanceRequest $form, MaintenanceRequest $maintenanceRequest, MaintenanceLifecycle $lifecycle): RedirectResponse
    {
        $this->currentTenant($form);
        $user = $form->user();

        abort_unless((new MaintenanceRequestPolicy)->viewOwn($user, $maintenanceRequest), 404);
        abort_unless($maintenanceRequest->isPortalParty($user), 404);

        try {
            $lifecycle->reopen($maintenanceRequest, $user, (string) $form->validated('body'));
        } catch (InvalidMaintenanceTransition $exception) {
            throw ValidationException::withMessages(['status' => $exception->getMessage()]);
        }

        $this->broadcastResourceChanged('maintenance', 'updated', $maintenanceRequest->id, $maintenanceRequest->workspace_id);

        return back()->with('success', __('maintenance.reopened'));
    }

    // ── Internals ────────────────────────────────────────────────────────

    /**
     * The identity scope for "the actor's own rows" (BR-80): reporter, the
     * request's lease client, or a current owner of the property —
     * mirrored in SQL from `MaintenanceRequest::isPortalParty`, with the
     * BR-82 audience flags applied so a request whose flag is off never
     * enters the portal index.
     */
    private function partyScope(Builder $query, User $user, Workspace $workspace): void
    {
        $query
            // A current owner of the request's property, if the owner flag is on.
            ->where(function (Builder $owner) use ($user, $workspace): void {
                $owner->where('is_owner_visible', true)
                    ->whereHas('property.ownerships', fn (Builder $o) => $o
                        ->whereNull('valid_until')
                        ->whereHas('ownerProfile', fn (Builder $p) => $p
                            ->where('workspace_id', $workspace->id)
                            ->where('user_id', $user->id)));
            })
            // The active-lease client of the request's lease, if the client flag is on.
            ->orWhere(function (Builder $client) use ($user, $workspace): void {
                $client->where('is_client_visible', true)
                    ->whereHas('lease.clientProfile', fn (Builder $p) => $p
                        ->where('workspace_id', $workspace->id)
                        ->where('user_id', $user->id));
            })
            // The reporter keeps their row unless BOTH portal flags are off.
            ->orWhere(function (Builder $reporter) use ($user): void {
                $reporter->where('reported_by_user_id', $user->id)
                    ->where(function (Builder $flags): void {
                        $flags->where('is_owner_visible', true)
                            ->orWhere('is_client_visible', true);
                    });
            });
    }

    /**
     * The BR-82 payload audience for the actor: `owner` on a current
     * ownership of the request's property, `client` on the request's
     * lease, `client` as the reporter-only fallback.
     */
    private function audienceFor(User $user, MaintenanceRequest $maintenanceRequest): string
    {
        $isCurrentOwner = $maintenanceRequest->property
            ->ownerships()
            ->whereNull('valid_until')
            ->whereHas('ownerProfile', fn (Builder $q) => $q
                ->where('workspace_id', $maintenanceRequest->workspace_id)
                ->where('user_id', $user->id))
            ->exists();

        if ($isCurrentOwner) {
            return 'owner';
        }

        $lease = $maintenanceRequest->lease;
        if ($lease !== null && (int) $lease->clientProfile->user_id === (int) $user->id) {
            return 'client';
        }

        return 'client';
    }

    private function runSubmission(callable $operation): MaintenanceRequest
    {
        try {
            return $operation();
        } catch (MaintenanceReporterNotAllowed|MaintenanceNotReportable $exception) {
            throw ValidationException::withMessages(['property_id' => $exception->getMessage()]);
        }
    }

    private function currentTenant(Request $request): Workspace
    {
        $workspace = $request->attributes->get('workspace');

        if (! $workspace instanceof Workspace) {
            throw new InvalidArgumentException('Workspace context is required.');
        }

        return $workspace;
    }

    /**
     * The portal row (plan §F ClientRequestRow): no assignee identity, no
     * `is_*_visible` flags, no lease/reporter internals, no costs.
     */
    private function clientRow(MaintenanceRequest $row): array
    {
        return [
            'id' => $row->id,
            'property' => $row->property->only(['id', 'property_code', 'name']),
            'category' => $row->category->value,
            'priority' => $row->priority->value,
            'status' => $row->status->value,
            'title' => $row->title,
            'description' => $row->description,
            'created_at' => $row->created_at?->toISOString(),
            'resolved_at' => $row->resolved_at?->toISOString(),
            'closed_at' => $row->closed_at?->toISOString(),
        ];
    }
}
