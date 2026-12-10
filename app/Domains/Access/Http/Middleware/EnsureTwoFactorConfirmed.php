<?php

declare(strict_types=1);

namespace App\Domains\Access\Http\Middleware;

use App\Domains\Settings\Models\AppSetting;
use App\Domains\Users\Models\User;
use App\Domains\Workspaces\Support\WorkspaceMembership;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Mandatory two-factor authentication for administrative identities (Phase
 * 2). The kit already ships TOTP 2FA (Fortify twoFactorAuthentication + the
 * Profile-page setup flow) and a `require_2fa_for_admins` platform setting —
 * this middleware is the enforcement that setting always promised but never
 * had.
 *
 * When the setting is on, any user who is a platform super admin OR holds an
 * MFA-required workspace role (`Admin`, `Branch Manager` — see
 * WorkspaceMembership::mfaRequiredRoles()) anywhere must have a CONFIRMED
 * TOTP device. Unconfirmed administrators are held at the profile page,
 * where the 2FA setup card lives; everything else redirects there until the
 * setup finishes.
 *
 * Allowed through while held: the profile page itself, Fortify's password
 * confirmation, the 2FA setup endpoints, email verification, logout. Guests
 * are untouched — the auth middleware stays the first gate.
 */
class EnsureTwoFactorConfirmed
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // Not signed in yet — `auth` middleware owns that flow.
        if ($user === null) {
            return $next($request);
        }

        // Already confirmed — nothing to enforce.
        if ($user->two_factor_confirmed_at !== null) {
            return $next($request);
        }

        if (! $this->isMfaRequiredFor($user)) {
            return $next($request);
        }

        // The routes the held administrator still needs: the profile page
        // hosts the 2FA setup card; password confirmation and the 2FA
        // endpoints are its dependencies; verification and logout stay
        // reachable.
        if ($this->isSetupRoute($request)) {
            return $next($request);
        }

        return redirect('/profile')->with('error', __('access.two_factor_required'));
    }

    /**
     * Full policy check, usable outside the middleware (the Inertia share
     * reads it for the Profile page's banner): the platform setting must be
     * on AND the identity must be administrative. Fail-open when the
     * settings row can't be read (fresh-install edge).
     */
    public function isMfaRequiredFor(User $user): bool
    {
        try {
            $required = AppSetting::current()->require_2fa_for_admins;
        } catch (Throwable) {
            return false;
        }

        if (! $required) {
            return false;
        }

        return $this->hasAdministrativeRole($user);
    }

    /**
     * Platform super admins by their flag; workspace Admins / Branch
     * Managers by holding the role on ANY workspace. Spatie's `roles()`
     * relation filters the pivot by the CURRENT permission team (null before
     * ResolveWorkspace has run), so the check reads `model_has_roles`
     * directly on the central connection — an assignment on any team counts.
     */
    public function hasAdministrativeRole(User $user): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        $mhr = config('permission.table_names.model_has_roles');
        $roles = config('permission.table_names.roles');

        return DB::connection(config('workspaces.database.central_connection'))
            ->table($mhr)
            ->join($roles, "{$mhr}.role_id", '=', "{$roles}.id")
            ->where("{$mhr}.model_id", $user->getKey())
            ->where("{$mhr}.model_type", $user->getMorphClass())
            ->whereIn("{$roles}.name", WorkspaceMembership::mfaRequiredRoles())
            ->exists();
    }

    private function isSetupRoute(Request $request): bool
    {
        return $request->is('profile')
            || $request->is('user/confirm-password')
            || $request->is('user/two-factor-authentication*')
            || $request->is('email/verify*')
            || $request->is('logout');
    }
}
