<?php

namespace App\Domains\Auth\Actions;

use App\Domains\Notifications\Notifications\WelcomeNotification;
use App\Domains\Profiles\Models\ClientProfile;
use App\Domains\Profiles\Models\OwnerProfile;
use App\Domains\Settings\Models\AppSetting;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Models\Workspace;
use App\Domains\Workspaces\Support\InvitationEmailVerification;
use App\Domains\Workspaces\Support\WorkspaceMembership;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use Spatie\Permission\Exceptions\RoleDoesNotExist;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules;

    /**
     * @param  array<string, string>  $input
     *
     * @throws ValidationException
     */
    public function create(array $input): User
    {
        // Phase 2: external audiences self-register as owner or client.
        // Staff roles are deliberately NOT selectable here — staff accounts
        // are administrator-provisioned (attachWorkspace / members page),
        // so self-registration can never mint an internal role.
        Validator::make($input, [
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class)],
            'password' => $this->passwordRules(),
            'account_type' => ['nullable', 'string', Rule::in(['owner', 'client'])],
        ])->validate();

        $user = User::create([
            'first_name' => $input['first_name'],
            'last_name' => $input['last_name'],
            'email' => $input['email'],
            'password' => $input['password'],
        ]);

        // The chosen account type maps to its workspace role; without one we
        // keep the platform-configured default (legacy behaviour, unchanged).
        $roleOverride = match ($input['account_type'] ?? null) {
            'owner' => 'Owner',
            'client' => 'Client',
            default => null,
        };

        $settings = AppSetting::current();

        if ($settings->send_welcome_notification) {
            $user->notify(new WelcomeNotification);
        }

        // If they reached registration via a workspace invitation matching this
        // email, the tokenised invite link already proved inbox control — mark
        // the email verified so they aren't asked to re-prove it. Strictly gated
        // (see InvitationEmailVerification). Done before Fortify fires the
        // Registered event so its verification-email listener (which guards on
        // ! hasVerifiedEmail()) won't send a now-pointless verification mail.
        // Guarded for non-HTTP callers (this is a Fortify singleton) where there
        // is no request session to read the invitation token from.
        $request = request();
        if ($request->hasSession()) {
            InvitationEmailVerification::attempt($user, $request->session());
        }

        // How the new user gets a workspace. In single-tenant mode (tenancy
        // off) everyone shares the one default workspace, so create_own is
        // ignored. In multi-tenant mode the configured registration_mode
        // decides: create_own leaves the user with NO workspace and defers to
        // the self-serve onboarding form — WorkspaceLandingController routes a
        // zero-workspace create_own user to `workspaces.onboarding.show`, where
        // they name and create their own space. join_default auto-joins the
        // shared default workspace below.
        $attachedWorkspace = null;
        if (! (config('workspaces.enabled') && config('workspaces.registration_mode') === 'create_own')) {
            $attachedWorkspace = $this->attachToDefaultWorkspace($user, $roleOverride ?? $settings->default_role ?? 'User');
        }

        // An owner / client gets their (empty) profile row immediately so the
        // profile page renders from first login; they fill it in themselves.
        // Phase R1: profiles are workspace-scoped rows (UNIQUE(workspace_id,
        // user_id)), so the profile is created only when a workspace was
        // actually attached — stamped with that workspace. firstOrCreate
        // keeps this idempotent for any retry path.
        if ($roleOverride === 'Owner' && $attachedWorkspace !== null) {
            OwnerProfile::firstOrCreate(['workspace_id' => $attachedWorkspace->id, 'user_id' => $user->id]);
        } elseif ($roleOverride === 'Client' && $attachedWorkspace !== null) {
            ClientProfile::firstOrCreate(['workspace_id' => $attachedWorkspace->id, 'user_id' => $user->id]);
        }

        return $user;
    }

    /**
     * New sign-ups auto-join the default workspace configured in
     * `tenancy.default_workspace_slug` (env: `WORKSPACES_DEFAULT_WORKSPACE`) with the
     * platform-configured default role. Roles are always workspace-scoped, so we
     * go through `WorkspaceMembership` to keep the pivot + role assignment in
     * sync. When the configured slug doesn't resolve we log a warning — the
     * user would land on the picker with nowhere to go until an admin attaches
     * them, which is worth surfacing.
     */
    private function attachToDefaultWorkspace(User $user, string $defaultRole): ?Workspace
    {
        $slug = config('workspaces.default_workspace_slug', 'default');

        $workspace = Workspace::query()->where('slug', $slug)->first();

        if ($workspace === null) {
            Log::warning('Default workspace not found for new user; skipping auto-join.', [
                'slug' => $slug,
                'user_id' => $user->id,
            ]);

            return null;
        }

        // Fall back to 'User' if the configured default role isn't one we
        // recognise as assignable — mirroring the previous swallowed
        // RoleDoesNotExist behaviour so a bad app-setting value can't block
        // registration.
        $role = in_array($defaultRole, WorkspaceMembership::assignableRoles(), true)
            ? $defaultRole
            : 'User';

        try {
            WorkspaceMembership::attach($user, $workspace, [$role]);
        } catch (RoleDoesNotExist) {
            $user->workspaces()->syncWithoutDetaching([$workspace->id]);
        }

        return $workspace;
    }
}
