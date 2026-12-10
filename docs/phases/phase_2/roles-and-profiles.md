# Roles, profiles and account management (Phase 2)

The Housing_4_Raajje identity layer: role mapping onto the kit's RBAC, the
Owner / Client profile entities, registration workflows and the mandatory-MFA
enforcement. Companion to `docs/branches.md` (Phase 1) — read that first for
the lean-module conventions this phase reuses.

## Job story

> As the housing organisation, I need identities and access rules for the
> internal staff and the external audiences (property owners, clients) so
> that everyone can hold exactly the data and actions their role implies —
> and sensitive owner data (ID documents, payout details) is protected by
> design, not by policy documents.

## Preflight decisions

| Question | Decision |
| --- | --- |
| Role architecture | The kit's Spatie-teams RBAC stays the single source of truth: role **templates** (`team_id = null`) + per-workspace assignments (`model_has_roles.team_id`). No second permission system. |
| System Administrator | Maps to the existing `Admin` workspace role. No rename — `role:Admin` middleware, the members page and existing seeds all reference it. It holds every new permission. |
| Branch Manager | New workspace role. Holds `manage branches` (Phase 1) + full profile administration **including** `view owner sensitive data`. Platform administration (users, settings) stays out of reach. ⚠️ Branch-level scoping (a manager restricted to *their* branch) remains deferred — Spatie teams only scope to workspace. Requires a design pass (pivot `is_manager` flag + policies) before Phase 3 hangs units/tenants off branches. |
| Staff / Property Specialist | New workspace role: manages clients, views owner contact info, **never** sees sensitive owner data. |
| Receptionist | New workspace role: front desk — client intake (`manage client profiles`) + lookups; no owner administration. |
| Property Owner / Client | New **external** roles: self-service only (`view dashboard`, `manage profile`). They cannot list or open anyone else's profiles. |
| Owner ↔ User | 1:1: `owner_profiles.user_id` unique FK, cascade on user delete. A profile exists only for Owner-role members (store validates the role). |
| Client ↔ User | Same shape: `client_profiles.user_id` unique FK + cascade. |
| Workspace isolation | Profiles are NOT workspace-scoped rows (they belong to the global user). Every route asserts the profile's user is a member of the active workspace → 404 otherwise; index/store filter by workspace role assignment. |
| Sensitive data | ID document (`id_type`, `id_number` unique, `id_expiry_date`) + payout (`payout_method`, `bank_*`, `payout_notes`). Returned ONLY inside a dedicated `sensitive` payload for Admin / Branch Manager / the owner themself — absent from every other response. Activity logs exclude these columns entirely (see `OwnerProfile::getActivitylogOptions`). |
| Client demographics | `date_of_birth`, `nationality`, `household_size` (the assignment's demographic fields), plus contact, `max_rent_budget` + `currency` (MVR default) and preferences (`preferred_islands`, bedroom range, `furnished`, `notes`). |
| Registration | Optional `account_type` (`owner` \| `client`) on `POST /register` → role + empty profile row. Absent → unchanged legacy default-role behaviour (invitations unaffected). Staff roles are NOT registrable — admin-provisioned only. |
| Staff provisioning | Existing flows: `/admin/users` creates accounts; workspace admins attach members + roles (`WorkspaceMembership::attach`). The new roles are simply added to `assignableRoles()`. |
| Mandatory MFA | The kit already ships TOTP 2FA + a `require_2fa_for_admins` setting **with no enforcement**. Phase 2 adds `EnsureTwoFactorConfirmed` middleware: when the setting is on, super admins / `Admin` / `Branch Manager` identities without a confirmed device are held at `/profile` (setup card lives there) until they finish. Everyone else unaffected; the Profile page shows a banner. |
| Modules | `owner_profile` + `client_profile` registered like `branch` (config default, module row, morph alias, `module:` route gating, sidebar entry). |

## Schema

### `owner_profiles`

| Column | Type | Notes |
| --- | --- | --- |
| id | bigint PK | |
| user_id | bigint FK → `users` | **unique**, cascade on delete |
| phone / alt_phone | string(30) NULL | |
| address | string NULL | |
| island | string(120) NULL | indexed |
| id_type | string(20) | `national_id` (default) \| `passport` |
| id_number | string(60) NULL | **globally unique** when present |
| id_expiry_date | date NULL | |
| payout_method | string(20) | `bank_transfer` (default) \| `cash` |
| bank_name / bank_account_number / bank_account_holder | NULL | payout details |
| payout_notes | string(500) NULL | |

Sensitive = `id_*` + `payout_*` + `bank_*`.

### `client_profiles`

`user_id` unique FK cascade · `phone` / `alt_phone` · `date_of_birth` ·
`nationality` · `household_size` · `preferred_islands` · `min_bedrooms` /
`max_bedrooms` · `furnished` (`any` default) · `max_rent_budget` decimal(12,2) ·
`currency` char(3) default `MVR` · `notes` · timestamps.

## Routes (`module:owner_profile` / `module:client_profile` gated)

| Verb | Path | Name |
| --- | --- | --- |
| GET / POST | `/owners` | `owners.index` / `owners.store` |
| GET / PUT | `/owners/{ownerProfile}` | `owners.show` / `owners.update` |
| GET / POST | `/clients` | `clients.index` / `clients.store` |
| GET / PUT | `/clients/{clientProfile}` | `clients.show` / `clients.update` |

Permission → action matrix (backend-enforced; frontend only hides):

| Action | Admin | Branch Manager | Staff | Receptionist | Owner | Client |
| --- | --- | --- | --- | --- | --- | --- |
| list/view owners (basic) | ✓ | ✓ | ✓ | ✓ | self only | ✗ |
| view owner sensitive | ✓ | ✓ | ✗ | ✗ | self | ✗ |
| create/edit owner profiles | ✓ | ✓ | ✗ | ✗ | self only | ✗ |
| list/view clients | ✓ | ✓ | ✓ | ✓ | ✗ | self only |
| create/edit client profiles | ✓ | ✓ | ✓ | ✓ | ✗ | self only |

## MFA enforcement

`EnsureTwoFactorConfirmed` (web group, after auth):
policy = `require_2fa_for_admins` setting ON **and** identity is a platform
super admin or holds `Admin`/`Branch Manager` on any workspace (direct
`model_has_roles` join — Spatie's relation is team-scoped and the middleware
runs before `ResolveWorkspace` sets a team). Unconfirmed administrators are
redirected to `/profile`; `/profile`, password confirmation, the 2FA setup
endpoints, email verification and logout stay reachable.
