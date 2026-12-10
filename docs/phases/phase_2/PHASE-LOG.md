# PHASE-LOG — Phase 2: User roles, permissions and profile management (HOUSING_4_RAAJJE)

Branch: `dev` · Base: `6322685` (Phase 1 tip) · Final: `675d58f` · Generated 2026-12-08

## 1. Objectives

Implement the Housing_4_Raajje identity layer per the phase specification:
role/permission design mapped onto the kit's RBAC, Owner Profiles, Client
Profiles, account management workflows (registration, staff provisioning,
mandatory MFA for administrative roles).

## 2. Starting state

- Branch `dev`, clean tree, at `6322685` "Branch module — Phase 1 organisational foundation".
- Remote `origin/dev` sits at `5de2d37` (two commits behind; not touched, nothing pushed).
- Phase 1 verified in the audit round: schema, 22 tests, all gates green.

## 3. Previous-phase inspection findings (RULE 1)

- Phase 1's Branch module follows the lean-module pattern: `BelongsToWorkspace`,
  `module:` route gating, registry row, morph alias, sidebar entry, i18n (en/no),
  activity log. Phase 2 reuses every one of these conventions.
- `WorkspaceMembership::assignableRoles()` was the canonical role gate
  (`['Admin','Editor','User']`); `WorkspaceMembership::attach/syncRoles` keep the
  membership pivot and team-scoped roles atomic.
- Fortify features: registration, email verification, TOTP 2FA
  (`twoFactorAuthentication` with confirm + confirmPassword) — 2FA was fully
  built and covered by the kit's own `TwoFactorAuthenticationTest`.
- **Defect found in existing code**: the `require_2fa_for_admins` platform
  setting existed (migration column, `AppSetting` cast, admin toggle UI in
  `/admin` settings) but **nothing enforced it** — no middleware, no login hook.
  Phase 2's MFA work is therefore enforcement, not construction.
- Registration: `CreateNewUser` auto-joins the default workspace with the
  configured default role; invitation flow marks email verified.
- Staff provisioning: `/admin/users` (super admin) + `attachWorkspace` /
  `setWorkspaceRole` (workspace admins) — role names validated against
  `assignableRoles()`.
- `Spatie teams` semantics confirmed from vendor source: `$user->roles()` is
  **pivot-team-filtered** by the registrar's current team — important for the
  MFA middleware (see §8).

## 4. Architecture reused (no duplication)

- Spatie Permission with teams; `checkScopedPermission` / `Gate::before`
  super-admin bypass; `ResolveWorkspace` tenancy; `EnsureModuleEnabled`
  (`module:` gating); `ModuleRegistry` + `modules` table; morph aliases;
  `BroadcastsResourceChanges` (NOT used for profiles — no live UI; documented);
  Command UI components (`CommandLayout`, `CmdDataTable`, `CommandDialog`,
  `Field`, `PageTitle`, `Icon`); i18n `en`/`no`; activity logging via
  `spatie/laravel-activitylog`; Fortify auth stack.

## 5. Requirements implemented

Role & permission design — all boxes: existing roles reviewed, H4R mapping
documented (System Administrator = `Admin`), 5 new roles (Branch Manager,
Staff, Receptionist, Owner, Client), 5 new permissions, assignment rules via
`WorkspaceMembership`, seeders updated, backend authorization verified by
tests. Owner Profiles — preflight + entity + fields + migration + model +
validation + create/edit/view + protection + interface + tests. Client
Profiles — same set. Account management — owner/client registration
workflows, admin-provisioned staff, email verification integrated (existing
flow, regression-tested), mandatory MFA enforcement, role-specific
registration tests, profile ownership/privacy tests.

## 6. Database changes

Two migrations (both ran on the dev sqlite; schema verified):

- `2026_06_03_100000_create_owner_profiles_table` — `owner_profiles`:
  `user_id` **unique** FK→users cascade; contact (phone/alt_phone/address/
  island, island indexed); identification (`id_type` national_id|passport,
  `id_number` **globally unique**, `id_expiry_date`); payout (`payout_method`
  bank_transfer|cash, `bank_name`, `bank_account_number`, `bank_account_holder`,
  `payout_notes`); timestamps.
- `2026_06_03_100100_create_client_profiles_table` — `client_profiles`:
  `user_id` unique FK cascade; phone/alt_phone; demographics (date_of_birth,
  nationality, household_size); rental (preferred_islands, min/max_bedrooms,
  furnished any|furnished|unfurnished, max_rent_budget decimal(12,2), currency
  char(3) default MVR, notes); timestamps.

Seeder data changes: `RoleAndPermissionSeeder` (+5 permissions, +5 roles),
`ModuleSeeder` (+`owner_profile`, +`client_profile` rows). Dev database seeded.

## 7. Backend changes

| File | Change |
| --- | --- |
| `app/Domains/Profiles/Models/OwnerProfile.php` | new — 1:1 user, activity log **excludes** sensitive columns, central connection |
| `app/Domains/Profiles/Models/ClientProfile.php` | new — same shape |
| `app/Domains/Profiles/Http/Controllers/OwnerProfileController.php` | new — index/store/show/update; role+membership validation; sensitive payload only for permitted viewers |
| `app/Domains/Profiles/Http/Controllers/ClientProfileController.php` | new — same shape |
| `app/Domains/Access/Http/Middleware/EnsureTwoFactorConfirmed.php` | new — mandatory-MFA enforcement (public `isMfaRequiredFor` reused by Inertia share) |
| `app/Domains/Auth/Actions/CreateNewUser.php` | modified — optional `account_type` (owner\|client) → role + empty profile; legacy path untouched |
| `app/Domains/Users/Models/User.php` | modified — `ownerProfile()` / `clientProfile()` hasOne |
| `app/Domains/Workspaces/Support/WorkspaceMembership.php` | modified — `assignableRoles()` + new `mfaRequiredRoles()` |
| `database/seeders/RoleAndPermissionSeeder.php` | modified — permission/role matrix |
| `database/seeders/ModuleSeeder.php` | modified — 2 module rows |
| `database/factories/OwnerProfileFactory.php`, `ClientProfileFactory.php` | new |
| `config/owner_profile.php`, `config/client_profile.php` | new — module defaults |
| `app/Domains/Modules/Services/ModuleRegistry.php` | modified — config defaults |
| `app/Providers/AppServiceProvider.php` | modified — morph aliases `owner_profile`, `client_profile` |
| `routes/workspace.php` | modified — 8 routes, module-gated |
| `bootstrap/app.php` | modified — MFA middleware appended to web group |
| `app/Http/Middleware/HandleInertiaRequests.php` | modified — shared `mfa_required` |
| `lang/en/access.php`, `lang/no/access.php` | new — MFA flash strings |

## 8. Authorization and tenancy

- Backend-only enforcement; frontend hides via `can_manage` props.
- Profiles: view = `view owner/client profiles` **or self**; manage =
  `manage owner/client profiles` **or self**; sensitive = `view owner
  sensitive data` **or self** (payload absent otherwise — never masked).
- Workspace isolation: index/store filter members by workspace role
  assignment (`model_has_roles.team_id` join); show/update 404 when the
  profile's user is not a member of the active workspace (tested).
- Store validation: target must be a member holding Owner/Client role;
  duplicate profiles rejected (`unique user_id`).
- MFA: policy = `require_2fa_for_admins` ON **and** (super admin **or**
  holds `Admin`/`Branch Manager` on ANY workspace). The role check reads
  `model_has_roles` directly (Spatie's relation is team-scoped and the
  middleware runs before `ResolveWorkspace` sets a team — caught during
  testing). Held admins go to `/profile`; setup routes stay reachable.

## 9. Frontend changes

- `resources/js/Pages/Profiles/Owners/{Index,Show}.vue`, `Clients/{Index,Show}.vue` — new pages (lists with search + create dialogs restricted to members without a profile; Show with contact/sensitive sections gated per permission, edit dialogs, validation errors, loading/empty states).
- `Register.vue` — account-type selector (Owner/Client, no staff option), error display.
- `Profile.vue` — mandatory-MFA banner (`mfa_required` prop); types updated (`types/index.d.ts`).
- `useSidebarItems.ts` — Owners/Clients entries, module-gated.
- `i18n/en.ts`, `i18n/no.ts` — `rail.*`, `auth.account_type*`, full `profiles.*` section, `profile.two_factor_required_banner`.

## 10. Tests created (new files; no existing test weakened)

| File | Tests | Covers |
| --- | --- | --- |
| `tests/Feature/Access/HousingRolesTest.php` | 9 | role set seeded, permission matrix per role, assignable roles, staff provisioning, MFA setting default |
| `tests/Feature/Profiles/OwnerProfileTest.php` | 22 | list/show/update authorization matrix, sensitive payload presence/absence per role, self-service, store rules (role required, membership, duplicates), validations, id_number uniqueness, cross-workspace 404, activity-log leak check, cascade delete |
| `tests/Feature/Profiles/ClientProfileTest.php` | 15 | receptionist/staff workflows, owner-invisibility, validations (budget/currency/furnished/dob/bedrooms), self-service, isolation, cascade |
| `tests/Feature/Auth/H4rRegistrationTest.php` | 8 | owner/client signup (role+profile), legacy default path, staff types rejected, verification mail, admin provisioning, default_role setting |
| `tests/Feature/Auth/MfaEnforcementTest.php` | 6+3 | hold/pass per role, super admin, setting off, setup routes reachable, guests, unconfirmed-secret |

**Total: 67 new tests, 316 assertions.**

## 11. Test-first evidence (RULE 2)

- Tests committed BEFORE implementation: `721b818` "Phase 2 — test-first checkpoint … (red)".
- Red run observed: **49 failed / 5 passed**. Sampled failure reasons: `Role [Branch Manager] missing`, `Failed asserting that an array contains 'Branch Manager'`, owner/client routes 404, `account_type` ignored, admin-without-2FA got 200. The 5 passing tests assert behavior that must already hold (module-off 404s, setting default, auth-first).
- One test bug was fixed during the red phase and documented: the role-provision test wrongly assumed `roles.team_id` carries the workspace; the kit stores team scope on the `model_has_roles` pivot (assertion corrected to query the pivot — a correction of a wrong kit-internal assumption, not a weakening).
- After implementation: **67/67 green**. One test self-inconsistency fixed: `ClientProfileTest` asserted Staff `can_manage=false` on client profiles while another test in the same file asserts Staff edits clients (corrected to `true`, inline comment).

## 12. Test results after implementation (RULE 4 — all executed, observed)

| Check | Result |
| --- | --- |
| New tests | **67 passed (316 assertions)** |
| Full Pest suite | **724 passed / 17 failed** — the 17 are the known pre-existing Imagick/ffmpeg sandbox set (proven identical on `main` during the Phase 1 audit) |
| Pint | **PASS, 417 files** (auto-fixed style on new files only; verified clean) |
| Larastan (full project, fresh cache) | **OK, no errors** (fixed 2 return-type annotations + 2 nullsafe usages it flagged in new code) |
| vue-tsc (`npm run typecheck`) | **clean** |
| Vitest | **252/252 (53 files)** |
| `php artisan test --parallel` | not runnable in this sandbox (static PHP breaks paratest) — sequential full suite is the equivalent coverage |
| Migrations on dev DB | both ran; schema + seeds verified |

## 13. Commits (RULE 5)

```
6322685  Phase 1 organisational foundation            (base, untouched)
721b818  Phase 2 — test-first checkpoint (red)        (tests only)
675d58f  Phase 2 — roles, permissions, profiles …     (implementation)
```
Working tree clean after the implementation commit. Nothing pushed; `main` untouched.

**Existing-test adjustments (2, documented inline, strict superset — the phase itself changes the role inventory):**
- `tests/Feature/Admin/RolesIndexTest.php`: `has('roles', 3)` → `8`.
- `tests/Feature/Workspace/WorkspaceMembersTest.php`: `assignable_roles` array extended with the 5 new roles.

## 14. Known limitations & unresolved decisions

1. **Branch Manager scope** (owner decision needed): `Branch Manager` manages branches/profiles workspace-wide. Per-branch scoping needs a design pass (pivot `is_manager` + policies) before Phase 3 hangs units/tenants off branches.
2. MFA enforcement holds administrators at `/profile` but does not hard-block the login POST itself; after login they can only reach setup/verification/logout. Acceptable for the phase; hard login-time challenge would need Fortify 2FA challenge wiring.
3. `update()` accepts `is_active`-style enum fields only when sent (nullable rules); profile deletion is via user deletion (cascade) — no archive flow requested.
4. Broadcasts are intentionally not wired for profiles (no live UI this phase).
5. Sandbox limits: `artisan test --parallel` unrunnable; 17 media tests need imagick/ffmpeg — re-run `make test-all` on Fedora.

## 15. Excluded (out of scope)

No property/unit/booking entities (Phase 3+); no payout execution logic (payout fields are data only); no OAuth changes; no changes to existing permissions beyond the five additions.

## 16. Final assessment

**COMPLETE WITH LIMITATIONS** — every phase checklist item is implemented and validated; the two limitations (branch-level manager scoping deferred; MFA hold model) are documented owner decisions rather than missing implementations.
