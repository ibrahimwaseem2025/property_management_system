<?php

declare(strict_types=1);

namespace App\Domains\Profiles\Services;

use App\Domains\Profiles\Enums\ClientProfileStatus;
use App\Domains\Profiles\Enums\OwnerProfileStatus;
use App\Domains\Profiles\Exceptions\InvalidProfileTransition;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Users\Models\User;

/**
 * ProfileLifecycle — the named service for owner/client profile status
 * transitions. Controllers call this; nothing mutates profile status
 * directly (the working agreement: illegal transition → domain exception →
 * 422).
 *
 * Transitions (blueprint §19 profile vocabularies):
 *
 *  Owner (pending|active|suspended):
 *    verify:   pending → active, suspended → active (reinstatement)
 *    suspend:  pending → suspended, active → suspended
 *
 *  Client (pending|active|inactive|blocked):
 *    verify (activate): pending/inactive/blocked → active
 *    block:             pending/active/inactive → blocked
 *
 * Verification records the acting staff member as the verifier, stamps
 * verified_at, and marks the profile phone verified when it carries a
 * phone (the BR-14 gate the R2 property submission consumes).
 */
final class ProfileLifecycle
{
    public function verifyOwner(OwnerProfile $profile, User $verifier): OwnerProfile
    {
        if ($profile->status === OwnerProfileStatus::Active) {
            throw InvalidProfileTransition::from($profile, 'active');
        }

        $profile->status = OwnerProfileStatus::Active;
        $profile->verified_by_user_id = $verifier->id;
        $profile->verified_at = now();

        if ($profile->phone !== null && $profile->phone !== '') {
            $profile->phone_verified_at = now();
        }

        $profile->save();

        return $profile;
    }

    public function suspendOwner(OwnerProfile $profile, ?string $reason = null): OwnerProfile
    {
        if ($profile->status === OwnerProfileStatus::Suspended) {
            throw InvalidProfileTransition::from($profile, 'suspended');
        }

        $profile->status = OwnerProfileStatus::Suspended;
        $profile->save();

        activity('owner_profile')
            ->performedOn($profile)
            ->event('suspended')
            ->withProperties(['reason' => $reason])
            ->log('Owner profile suspended');

        return $profile;
    }

    public function verifyClient(ClientProfile $profile, User $verifier): ClientProfile
    {
        if ($profile->status === ClientProfileStatus::Active) {
            throw InvalidProfileTransition::from($profile, 'active');
        }

        $profile->status = ClientProfileStatus::Active;
        $profile->verified_by_user_id = $verifier->id;
        $profile->verified_at = now();

        if ($profile->phone !== null && $profile->phone !== '') {
            $profile->phone_verified_at = now();
        }

        $profile->save();

        return $profile;
    }

    public function blockClient(ClientProfile $profile, ?string $reason = null): ClientProfile
    {
        if ($profile->status === ClientProfileStatus::Blocked) {
            throw InvalidProfileTransition::from($profile, 'blocked');
        }

        $profile->status = ClientProfileStatus::Blocked;
        $profile->save();

        activity('client_profile')
            ->performedOn($profile)
            ->event('blocked')
            ->withProperties(['reason' => $reason])
            ->log('Client profile blocked');

        return $profile;
    }
}
