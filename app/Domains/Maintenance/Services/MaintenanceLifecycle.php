<?php

declare(strict_types=1);

namespace App\Domains\Maintenance\Services;

use App\Domains\Leases\Enums\LeaseStatus;
use App\Domains\Leases\Models\Lease;
use App\Domains\Maintenance\Enums\MaintenanceCategory;
use App\Domains\Maintenance\Enums\MaintenancePriority;
use App\Domains\Maintenance\Enums\MaintenanceStatus;
use App\Domains\Maintenance\Enums\MaintenanceUpdateVisibility;
use App\Domains\Maintenance\Exceptions\InvalidMaintenanceTransition;
use App\Domains\Maintenance\Exceptions\MaintenanceCostApprovalDenied;
use App\Domains\Maintenance\Exceptions\MaintenanceNotReportable;
use App\Domains\Maintenance\Exceptions\MaintenanceReporterNotAllowed;
use App\Domains\Maintenance\Models\MaintenanceCost;
use App\Domains\Maintenance\Models\MaintenanceRequest;
use App\Domains\Maintenance\Models\MaintenanceStatusHistory;
use App\Domains\Maintenance\Models\MaintenanceUpdate;
use App\Domains\Notifications\Notifications\MaintenanceSubmittedNotification;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Property\Models\Property;
use App\Domains\Users\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * MaintenanceLifecycle — the exclusive writer of the ST-07 domain
 * (requests, status history, updates, costs). Controllers never mutate
 * the status column directly; every walk goes through here, which
 * validates the transition, stamps the timestamps, writes the append-only
 * history row, keeps the BR-82 timeline and dispatches the BR-81
 * notifications AFTER the transactional write has committed.
 *
 * Reporter roles (BR-80): a client may report only against a property
 * where they hold an ACTIVE lease; an owner only against their own
 * property; staff (workspace members without a portal profile in that
 * workspace, plus super-admins) on anyone's behalf. Deny by default.
 */
class MaintenanceLifecycle
{
    public function submit(Property $property, User $reporter, array $attrs): MaintenanceRequest
    {
        $role = $this->resolveReporterRole($property, $reporter);

        $category = $attrs['category'] ?? null;
        if (MaintenanceCategory::tryFrom((string) $category) === null) {
            throw ValidationException::withMessages(['category' => 'Unknown maintenance category.']);
        }

        $priority = MaintenancePriority::tryFrom((string) ($attrs['priority'] ?? 'normal'))
            ?? throw ValidationException::withMessages(['priority' => 'Unknown maintenance priority.']);

        if (trim((string) ($attrs['title'] ?? '')) === '' || trim((string) ($attrs['description'] ?? '')) === '') {
            throw ValidationException::withMessages(['title' => 'A title and a description are required.']);
        }

        $workspaceId = (int) $property->workspace_id;
        $branchId = (int) $property->branch_id;

        $request = DB::transaction(function () use ($property, $reporter, $role, $category, $priority, $attrs, $workspaceId, $branchId): MaintenanceRequest {
            /** @var MaintenanceRequest $request */
            $request = MaintenanceRequest::query()->create([
                'workspace_id' => $workspaceId,
                'branch_id' => $branchId,
                'property_id' => $property->id,
                'lease_id' => $role['lease']?->id,
                'reported_by_user_id' => $reporter->id,
                'category' => $category,
                'priority' => $priority,
                'title' => trim((string) $attrs['title']),
                'description' => trim((string) $attrs['description']),
                'status' => MaintenanceStatus::Submitted,
            ]);

            $this->writeHistory($request, null, MaintenanceStatus::Submitted, $reporter->id);

            return $request;
        });

        // BR-81: submission notifies the branch staff and the owners — the
        // reporter (who triggered it) is never told about their own report.
        $this->notifySubmission($property, $request, $reporter);

        return $request->refresh();
    }

    public function triage(MaintenanceRequest $request, User $actor, ?string $note = null): MaintenanceRequest
    {
        return $this->transition(
            $request->refresh(),
            $actor,
            MaintenanceStatus::Triaged,
            fn (MaintenanceRequest $r): bool => $r->status->exits() !== [] && in_array(MaintenanceStatus::Triaged, $r->status->exits(), true),
            function (MaintenanceRequest $r) use ($actor, $note): void {
                $r->forceFill(['triaged_at' => now()])->saveQuietly();
                if ($note !== null && trim($note) !== '') {
                    $this->writeUpdate($r, $actor, $note, MaintenanceUpdateVisibility::Public, null, null);
                }
            },
        );
    }

    public function assign(MaintenanceRequest $request, User $actor, User $assignee, ?string $note = null): MaintenanceRequest
    {
        $this->assertStaffActor($request, $actor, 'assign');

        if (! $this->isStaffUser($assignee, (int) $request->workspace_id)) {
            throw ValidationException::withMessages(['assignee' => 'Only a staff member can be assigned to a maintenance request.']);
        }

        return $this->transition(
            $request->refresh(),
            $actor,
            MaintenanceStatus::Assigned,
            fn (MaintenanceRequest $r): bool => in_array(MaintenanceStatus::Assigned, $r->status->exits(), true),
            function (MaintenanceRequest $r) use ($actor, $assignee, $note): void {
                $r->forceFill(['assigned_to_user_id' => $assignee->id])->saveQuietly();
                if ($note !== null && trim($note) !== '') {
                    $this->writeUpdate($r, $actor, $note, MaintenanceUpdateVisibility::Public, null, null);
                }
            },
        );
    }

    /**
     * Post a progress note. The first progress note on an ASSIGNED request
     * moves it to in_progress (ST-07); further notes keep the state.
     */
    public function progress(MaintenanceRequest $request, User $actor, string $body, string $visibility = 'public'): MaintenanceRequest
    {
        $visibilityEnum = MaintenanceUpdateVisibility::tryFrom($visibility)
            ?? throw ValidationException::withMessages(['visibility' => 'An update is public or internal.']);

        if (trim($body) === '') {
            throw ValidationException::withMessages(['body' => 'An update needs a body.']);
        }

        $request = $request->refresh();

        if ($request->status === MaintenanceStatus::Assigned) {
            return $this->transition(
                $request,
                $actor,
                MaintenanceStatus::InProgress,
                fn (MaintenanceRequest $r): bool => in_array(MaintenanceStatus::InProgress, $r->status->exits(), true),
                function (MaintenanceRequest $r) use ($actor, $body, $visibilityEnum): void {
                    $this->writeUpdate($r, $actor, $body, $visibilityEnum, MaintenanceStatus::Assigned->value, MaintenanceStatus::InProgress->value);
                },
            );
        }

        if ($request->status !== MaintenanceStatus::InProgress) {
            throw new InvalidMaintenanceTransition(
                "A progress update is only possible while work is underway (this one is '{$request->status->value}').",
            );
        }

        return DB::transaction(function () use ($request, $actor, $body, $visibilityEnum): MaintenanceRequest {
            $this->writeUpdate($request, $actor, $body, $visibilityEnum);

            return $request;
        });
    }

    public function resolve(MaintenanceRequest $request, User $actor, string $resolutionNotes, ?string $body = null): MaintenanceRequest
    {
        if (trim($resolutionNotes) === '') {
            throw ValidationException::withMessages(['resolutionNotes' => 'Resolution notes are mandatory.']);
        }

        return $this->transition(
            $request->refresh(),
            $actor,
            MaintenanceStatus::Resolved,
            fn (MaintenanceRequest $r): bool => in_array(MaintenanceStatus::Resolved, $r->status->exits(), true),
            function (MaintenanceRequest $r) use ($actor, $resolutionNotes, $body): void {
                $r->forceFill(['resolution_notes' => trim($resolutionNotes), 'resolved_at' => now()])->saveQuietly();
                if ($body !== null && trim($body) !== '') {
                    $this->writeUpdate($r, $actor, $body, MaintenanceUpdateVisibility::Public, MaintenanceStatus::InProgress->value, MaintenanceStatus::Resolved->value);
                }
            },
        );
    }

    public function reopen(MaintenanceRequest $request, User $actor, string $body): MaintenanceRequest
    {
        if (trim($body) === '') {
            throw ValidationException::withMessages(['body' => 'A reopen needs a reason the staff can act on.']);
        }

        return $this->transition(
            $request->refresh(),
            $actor,
            MaintenanceStatus::InProgress,
            fn (MaintenanceRequest $r): bool => in_array(MaintenanceStatus::InProgress, $r->status->exits(), true),
            function (MaintenanceRequest $r) use ($actor, $body): void {
                $r->forceFill(['resolved_at' => null, 'resolution_notes' => null])->saveQuietly();
                $this->writeUpdate($r, $actor, $body, MaintenanceUpdateVisibility::Public, MaintenanceStatus::Resolved->value, MaintenanceStatus::InProgress->value);
            },
        );
    }

    /**
     * Close a RESOLVED request. The reporter confirms (UC-17); managing
     * staff may close on their behalf.
     */
    public function close(MaintenanceRequest $request, User $actor): MaintenanceRequest
    {
        $request = $request->refresh();

        $isReporter = (int) $request->reported_by_user_id === (int) $actor->id;
        $isStaff = $actor->isSuperAdmin() || $this->isStaffUser($actor, (int) $request->workspace_id);

        if (! $isReporter && ! $isStaff) {
            throw new MaintenanceNotReportable('Only the reporter or managing staff can confirm the close.');
        }

        return $this->transition(
            $request,
            $actor,
            MaintenanceStatus::Closed,
            fn (MaintenanceRequest $r): bool => in_array(MaintenanceStatus::Closed, $r->status->exits(), true),
            function (MaintenanceRequest $r): void {
                $r->forceFill(['closed_at' => now()])->saveQuietly();
            },
        );
    }

    public function cancel(MaintenanceRequest $request, User $actor, string $reason): MaintenanceRequest
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A cancellation reason is mandatory.']);
        }

        return $this->transition(
            $request->refresh(),
            $actor,
            MaintenanceStatus::Cancelled,
            fn (MaintenanceRequest $r): bool => in_array(MaintenanceStatus::Cancelled, $r->status->exits(), true),
            function (MaintenanceRequest $r) use ($actor, $reason): void {
                $this->writeUpdate($r, $actor, $reason, MaintenanceUpdateVisibility::Internal, null, null);
            },
            $reason,
        );
    }

    /**
     * Staff-only: narrow the portal audience for this request. The BR-82
     * update visibility rides on top of these flags and is never relaxed
     * by them.
     */
    public function setPortalVisibility(MaintenanceRequest $request, User $actor, bool $ownerVisible, bool $clientVisible): MaintenanceRequest
    {
        $this->assertStaffActor($request, $actor, 'set the portal visibility');

        return DB::transaction(function () use ($request, $ownerVisible, $clientVisible): MaintenanceRequest {
            $request->forceFill([
                'is_owner_visible' => $ownerVisible,
                'is_client_visible' => $clientVisible,
            ])->save();

            return $request->refresh();
        });
    }

    // ── Costs ────────────────────────────────────────────────────────────

    public function recordCost(MaintenanceRequest $request, User $actor, array $attrs): MaintenanceCost
    {
        $amount = (string) ($attrs['amount'] ?? '');
        $description = trim((string) ($attrs['description'] ?? ''));

        if ($amount === '' || (float) $amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'A cost amount must be greater than zero.']);
        }

        if ($description === '') {
            throw ValidationException::withMessages(['description' => 'A cost needs a description.']);
        }

        $cost = MaintenanceCost::query()->create([
            'workspace_id' => $request->workspace_id,
            'maintenance_request_id' => $request->id,
            'recorded_by_user_id' => $actor->id,
            'amount' => $amount,
            'description' => $description,
            'vendor' => $attrs['vendor'] ?? null,
            'reference' => $attrs['reference'] ?? null,
        ]);

        return $cost->refresh();
    }

    /**
     * Approve a recorded cost — by a DIFFERENT staff member than the
     * recorder (four-eyes). The stamp is the immutability line: the model
     * refuses every later update or delete.
     */
    public function approveCost(MaintenanceCost $cost, User $actor): MaintenanceCost
    {
        $cost = $cost->refresh();

        if ($cost->isApproved()) {
            throw new MaintenanceCostApprovalDenied('This cost is already approved.');
        }

        if ((int) $cost->recorded_by_user_id === (int) $actor->id) {
            throw new MaintenanceCostApprovalDenied('The recorder cannot approve their own cost (four-eyes).');
        }

        if (! $actor->isSuperAdmin() && ! $this->isStaffUser($actor, (int) $cost->workspace_id)) {
            throw new MaintenanceCostApprovalDenied('Only staff can approve maintenance costs.');
        }

        $cost->forceFill([
            'approved_by_user_id' => $actor->id,
            'approved_at' => now(),
        ])->save();

        return $cost->refresh();
    }

    // ── Internals ────────────────────────────────────────────────────────

    /**
     * The generic ST-07 move: validate the exit set, run the whole walk
     * (status claim, timestamps via the hook, history row) in one
     * transaction, then return the fresh request.
     *
     * @param  callable(MaintenanceRequest): bool  $allowed
     * @param  callable(MaintenanceRequest): void  $hook
     */
    private function transition(MaintenanceRequest $request, User $actor, MaintenanceStatus $to, callable $allowed, callable $hook, ?string $reason = null): MaintenanceRequest
    {
        $from = $request->status;

        if (! $allowed($request)) {
            throw new InvalidMaintenanceTransition(
                "A request cannot move from '{$from->value}' to '{$to->value}' (ST-07).",
            );
        }

        return DB::transaction(function () use ($request, $actor, $from, $to, $hook, $reason): MaintenanceRequest {
            // The conditional claim: two concurrent actors race on the
            // status column — exactly one write survives.
            $claimed = MaintenanceRequest::query()
                ->whereKey($request->id)
                ->where('status', $from->value)
                ->update(['status' => $to->value]);

            if ($claimed !== 1) {
                throw new InvalidMaintenanceTransition(
                    "The request moved on meanwhile (no longer '{$from->value}'); re-read and retry.",
                );
            }

            $request->refresh();
            $hook($request);

            $this->writeHistory($request, $from, $to, $actor->id, $reason);

            return $request->refresh();
        });
    }

    private function writeHistory(MaintenanceRequest $request, ?MaintenanceStatus $from, MaintenanceStatus $to, ?int $actorId, ?string $reason = null): MaintenanceStatusHistory
    {
        return MaintenanceStatusHistory::query()->create([
            'workspace_id' => $request->workspace_id,
            'maintenance_request_id' => $request->id,
            'old_status' => $from?->value,
            'new_status' => $to->value,
            'changed_by_user_id' => $actorId,
            'reason' => $reason,
        ]);
    }

    private function writeUpdate(MaintenanceRequest $request, User $author, string $body, MaintenanceUpdateVisibility $visibility, ?string $fromStatus = null, ?string $toStatus = null): MaintenanceUpdate
    {
        return MaintenanceUpdate::query()->create([
            'workspace_id' => $request->workspace_id,
            'maintenance_request_id' => $request->id,
            'author_user_id' => $author->id,
            'visibility' => $visibility,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'body' => $body,
        ]);
    }

    /**
     * BR-80 — classify the reporter against the property. Client (active
     * lease on THIS property) → owner (current ownership) → staff
     * (workspace member without a portal profile, or super-admin).
     *
     * @return array{role: string, lease: Lease|null}
     */
    private function resolveReporterRole(Property $property, User $reporter): array
    {
        $workspaceId = (int) $property->workspace_id;

        // 1. The client path: the reporter's workspace client profile holds
        //    an ACTIVE lease on this property.
        $clientProfile = ClientProfile::query()
            ->where('workspace_id', $workspaceId)
            ->where('user_id', $reporter->id)
            ->first();

        if ($clientProfile !== null) {
            $lease = Lease::query()
                ->where('workspace_id', $workspaceId)
                ->where('property_id', $property->id)
                ->where('client_profile_id', $clientProfile->id)
                ->where('status', LeaseStatus::Active->value)
                ->orderBy('id')
                ->first();

            if ($lease !== null) {
                return ['role' => 'client', 'lease' => $lease];
            }
        }

        // 2. The owner path: the reporter's workspace owner profile is a
        //    CURRENT owner of the property.
        $isOwner = $property->ownerships()
            ->whereNull('valid_until')
            ->whereHas('ownerProfile', fn ($q) => $q->where('workspace_id', $workspaceId)->where('user_id', $reporter->id))
            ->exists();

        if ($isOwner) {
            return ['role' => 'owner', 'lease' => null];
        }

        // 3. The staff path: a workspace member with no portal profile in
        //    this workspace reports on behalf of anyone.
        if ($reporter->isSuperAdmin() || $this->isStaffUser($reporter, $workspaceId)) {
            return ['role' => 'staff', 'lease' => null];
        }

        throw new MaintenanceReporterNotAllowed(
            'Only the property\'s owner, a client with an active lease on it, or workspace staff can report an issue here (BR-80).',
        );
    }

    /**
     * Staff standing: a member of the workspace who holds NO owner/client
     * profile in it (portal profiles make the user a party, not staff).
     */
    private function isStaffUser(User $user, int $workspaceId): bool
    {
        $hasPortalProfile = $user->ownerProfiles()->where('workspace_id', $workspaceId)->exists()
            || $user->clientProfiles()->where('workspace_id', $workspaceId)->exists();

        if ($hasPortalProfile) {
            return false;
        }

        return $user->workspaces()->whereKey($workspaceId)->exists();
    }

    private function assertStaffActor(MaintenanceRequest $request, User $actor, string $action): void
    {
        if ($actor->isSuperAdmin()) {
            return;
        }

        if (! $this->isStaffUser($actor, (int) $request->workspace_id)) {
            throw new MaintenanceNotReportable("Only staff can {$action} for a maintenance request.");
        }
    }

    /**
     * BR-81: the branch staff (the branch_user pivot) and the property's
     * current owners hear about the report; the reporter is skipped.
     */
    private function notifySubmission(Property $property, MaintenanceRequest $request, User $reporter): void
    {
        $recipients = collect();

        $branch = $property->branch()->first();
        if ($branch !== null) {
            $recipients = $recipients->merge($branch->users()->get());
        }

        $ownerProfiles = $property->ownerships()
            ->whereNull('valid_until')
            ->with('ownerProfile')
            ->get()
            ->pluck('ownerProfile')
            ->filter()
            ->values();

        foreach ($ownerProfiles as $ownerProfile) {
            if ($ownerProfile->user_id !== null) {
                $recipients->push(User::query()->find($ownerProfile->user_id));
            }
        }

        $recipients = $recipients
            ->filter()
            ->unique('id')
            ->reject(fn (User $user): bool => (int) $user->id === (int) $reporter->id)
            ->values();

        if ($recipients->isNotEmpty()) {
            Notification::send($recipients, new MaintenanceSubmittedNotification($request->refresh()));
        }
    }
}
