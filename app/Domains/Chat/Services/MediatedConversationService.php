<?php

declare(strict_types=1);

namespace App\Domains\Chat\Services;

use App\Domains\Acquisition\Models\RentalApplication;
use App\Domains\Branches\Models\Branch;
use App\Domains\Chat\Exceptions\MediatedConversationBlocked;
use App\Domains\Chat\Models\Conversation;
use App\Domains\Leases\Models\Lease;
use App\Domains\Maintenance\Models\MaintenanceRequest;
use App\Domains\Property\Models\Property;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * MediatedConversationService — the BR-84 brain (UC-18): business-context
 * threads on `conversations.kind='mediated'`, participants resolved from
 * the CONTEXT (never hand-picked), and always at least one staff
 * participant who can read everything. There is no private owner↔client
 * thread — not through this service, and not through the kit's own
 * conversation store (ChatController consults assertStaffIncluded /
 * classify before creating any conversation, AC-9.3).
 *
 * Classification rule: a user is an EXTERNAL party when they hold an
 * owner or client profile (portal identity); a user is STAFF when they
 * are a super-admin or hold no portal profile anywhere. A mediated thread
 * needs ≥ 1 staff participant; a composition without one is refused.
 */
class MediatedConversationService
{
    /**
     * The mediated context vocabulary (data-dictionary §1.2). Stored as
     * morph aliases via getMorphClass().
     */
    public const CONTEXT_TYPES = ['property', 'application', 'lease', 'maintenance_request'];

    public function __construct() {}

    /**
     * Open (or reuse) the mediated thread for a business context. All
     * context parties + at least one staff member are attached; the
     * thread carries the context's branch for supervision.
     */
    public function forContext(Model $context, User $actor): Conversation
    {
        $alias = $context->getMorphClass();

        if (! in_array($alias, self::CONTEXT_TYPES, true)) {
            throw new MediatedConversationBlocked(
                sprintf("'%s' is not a mediated-conversation context (expected %s).", $alias, implode(', ', self::CONTEXT_TYPES)),
            );
        }

        $participants = $this->participantsFor($context);
        $this->assertStaffIncluded($participants);

        /** @var Conversation|null $existing */
        $existing = Conversation::query()
            ->where('context_type', $alias)
            ->where('context_id', $context->getKey())
            ->first();

        if ($existing !== null) {
            $missing = $participants->pluck('id')->diff($existing->users()->pluck('users.id'));
            if ($missing->isNotEmpty()) {
                $existing->users()->syncWithoutDetaching($missing->all());
            }

            return $existing;
        }

        $conversation = Conversation::query()->create([
            // Mediated threads are never 1:1 personal chats — the kit's
            // is_group flag keeps them out of findDirectBetween's path.
            'title' => sprintf('Mediated — %s #%d', $alias, (int) $context->getKey()),
            'is_group' => true,
            'kind' => 'mediated',
            'context_type' => $alias,
            'context_id' => (int) $context->getKey(),
            'branch_id' => $context->getAttribute('branch_id'),
            'created_by' => $actor->id,
        ]);

        $conversation->users()->syncWithoutDetaching($participants->pluck('id')->all());

        return $conversation->refresh();
    }

    /**
     * Refuse any composition without a staff participant — the service
     * gate behind AC-9.3 (no private owner↔client chat). Returns true
     * when the composition is legal.
     *
     * @param  iterable<User>  $users
     */
    public function assertStaffIncluded(iterable $users): bool
    {
        $users = collect($users);

        if ($users->contains(fn (User $user): bool => $this->isStaff($user))) {
            return true;
        }

        throw new MediatedConversationBlocked(
            'A conversation between portal parties needs at least one staff participant who can read everything (BR-84).',
        );
    }

    /**
     * Classify a kit-chat composition: 'internal' (staff only — the kit's
     * own conversations, unchanged) or 'mediated' (staff + portal
     * parties). Throws for external-only compositions (AC-9.3).
     *
     * @param  iterable<User>  $others
     */
    public function classify(User $creator, iterable $others): string
    {
        $all = collect([$creator])->merge(collect($others));

        $this->assertStaffIncluded($all);

        $hasExternal = $all->contains(fn (User $user): bool => ! $this->isStaff($user));

        return $hasExternal ? 'mediated' : 'internal';
    }

    /**
     * Whether the user counts as STAFF for BR-84: super-admins always;
     * otherwise a user without any owner/client portal profile.
     */
    public function isStaff(User $user): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        return ! ($user->ownerProfiles()->exists() || $user->clientProfiles()->exists());
    }

    /**
     * The context's parties. Every resolution includes the staff side of
     * the relationship; a context without any staff participant fails the
     * assertStaffIncluded gate downstream.
     *
     * @return Collection<int, User>
     */
    private function participantsFor(Model $context): Collection
    {
        $users = collect();

        switch ($context->getMorphClass()) {
            case 'lease':
                /** @var Lease $context */
                $users->push($this->findUser((int) $context->ownerProfile->user_id));
                $users->push($this->findUser((int) $context->clientProfile->user_id));
                $users->push($this->findUser((int) $context->executing_staff_user_id));
                break;

            case 'maintenance_request':
                /** @var MaintenanceRequest $context */
                $users->push($this->findUser((int) $context->reported_by_user_id));
                if ($context->assigned_to_user_id !== null) {
                    $users->push($this->findUser((int) $context->assigned_to_user_id));
                }
                // The branch's staff supervise the repair.
                $users = $users->merge($this->branchStaff($context->branch_id));
                if ($context->is_owner_visible) {
                    $owners = $context->property->ownerships()
                        ->whereNull('valid_until')
                        ->with('ownerProfile')
                        ->get()
                        ->pluck('ownerProfile')
                        ->filter()
                        ->pluck('user_id')
                        ->filter();
                    foreach ($owners as $userId) {
                        $users->push($this->findUser((int) $userId));
                    }
                }
                break;

            case 'property':
                /** @var Property $context */
                $users = $users->merge($this->branchStaff($context->branch_id));
                $owners = $context->ownerships()
                    ->whereNull('valid_until')
                    ->with('ownerProfile')
                    ->get()
                    ->pluck('ownerProfile')
                    ->filter()
                    ->pluck('user_id')
                    ->filter();
                foreach ($owners as $userId) {
                    $users->push($this->findUser((int) $userId));
                }
                break;

            case 'application':
                /** @var RentalApplication $context */
                $users->push($this->findUser((int) $context->clientProfile->user_id));
                if ($context->reviewed_by_user_id !== null) {
                    $users->push($this->findUser((int) $context->reviewed_by_user_id));
                }
                break;
        }

        return $users
            ->filter()
            ->unique('id')
            ->values();
    }

    private function findUser(int $userId): ?User
    {
        return User::query()->find($userId);
    }

    /**
     * The staff members attached to a branch (the branch_user pivot). The
     * pivot can carry the workspace team context — resolve without it.
     */
    private function branchStaff(?int $branchId): Collection
    {
        if ($branchId === null) {
            return collect();
        }

        $branch = Branch::query()->withoutGlobalScopes()->find($branchId);

        return $branch !== null
            ? $branch->users()->get()->filter(fn (User $user): bool => $this->isStaff($user))
            : collect();
    }
}
