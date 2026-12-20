# 01 — Architecture Audit and Evidence Register

**Purpose:** establish what the repository actually contains before modelling. This is the source-of-truth baseline for all other files in this package.

**Audit baseline:** branch `hase03-r2-property-foundation`, HEAD `b210876` ("Phase R3 — phase log, domain doc, data-dictionary §6 analog"). Working tree contains only pre-existing documentation moves (`docs/database_schema/IMPLEMENTATION-ROADMAP.md` → `docs/IMPLEMENTATION-ROADMAP.md`, untracked `docs/project_docs.zip` — the roadmap file was later removed from the repository; see `docs/decisions/DECISIONS.md` D-3); this session changed no file outside `docs/architecture/`.

---

## 1. Sources inspected, in authority order

| # | Source | What it gives | Trust level |
|---|---|---|---|
| 1 | `database/migrations/*.php` | Physical tables, columns, keys, indexes | Highest for existing structure |
| 2 | `app/Domains/**` | Models, services, policies, controllers, middleware | Highest for behaviour |
| 3 | `routes/web.php`, `routes/workspace.php`, `routes/channels.php` | Public HTTP surface and workspace routing | Highest |
| 4 | `database/seeders/*.php`, `database/factories/*.php` | Seeded roles, modules, demo data | High |
| 5 | `tests/Feature/**` | Behaviour contracts that are asserted by tests | High |
| 6 | `docs/phases/**` (PHASE-LOG + domain docs for Phase 1, 2, 01, R1, R2, R3) | Implemented decisions and deviations | High, but historical |
| 7 | `docs/database_schema/FINAL-INTEGRATED-SCHEMA.md`, `SCHEMA-RECONCILIATION.md` (the roadmap file was removed; the approved design continues in the schema documents and the phase logs — `docs/decisions/DECISIONS.md` D-3) | Approved design for the remaining schema (R1–R9) | Approved design, not proof of code |
| 8 | `docs/role_requirements/*.md` | Role dashboard specifications and user stories | Requirement wish-list; not proof of code |
| 9 | `AGENTS.md`, `README.md` | Project conventions and stack | Context |

---

## 2. Technology and runtime (verified)

- Laravel 13, PHP 8.5, PostgreSQL 17, Redis 7 (`AGENTS.md`; `docker-compose.yml`).
- Vue 3 + TypeScript, Inertia.js, Pinia, Tailwind v4, PrimeVue v4 limited to DataTable/MultiSelect/ConfirmDialog/Password (`package.json`, `resources/js/`).
- Auth: Laravel Fortify + Sanctum. Features enabled (`config/fortify.php`): registration, password reset, email verification, profile update, password update, two-factor authentication with confirmation.
- RBAC: Spatie Permission with teams where `team_id` = workspace id (`RoleAndPermissionSeeder`).
- Real-time: Reverb/Echo with generic `ResourceChanged` broadcasts (`AGENTS.md`, `app/Support/Events`).
- Testing: Pest 4, PHPUnit, Vitest (`tests/`, `vitest.config.ts`).

---

## 3. Implemented domains and their layers

### 3.1 Platform core (project starter kit)

| System | Implementation evidence | Status |
|---|---|---|
| Users and auth | `app/Domains/Auth`, `app/Domains/Users`, Fortify actions, 2FA columns migration | Implemented |
| Workspaces and membership | `app/Domains/Workspaces`, `ResolveWorkspace` / `BindDefaultWorkspace`, invitations | Implemented |
| Roles and permissions | `app/Domains/Access`, `RoleAndPermissionSeeder`, `Gate::before` for super admin | Implemented |
| Modules registry | `modules` table, `ModuleSeeder`, `EnsureModuleEnabled`, per-workspace module features | Implemented |
| Files | `app/Domains/Files` (polymorphic `FileOwner`, shares, quotas, trash, preview jobs) | Implemented |
| Chat | `conversations`, `conversation_user`, `messages`, `CHAT_ENABLED` off by default | Implemented (generic) |
| Notifications and email templates | `notifications` table, `EmailTemplate`, `MailLayout`, MJML pipeline, `config/mail-templates.php` | Implemented (generic) |
| Settings | `app_settings`, `user_settings`, `EnforceAppSettings` | Implemented |
| Admin operations | `/admin/*` users, workspaces, roles, permissions, settings, modules, mail, storage, backups, system, monitoring | Implemented |
| Activity log | `spatie/activitylog` with workspace id; `LogsActivity` on domain models | Implemented |

### 3.2 Housing_4_Raajje domain modules

| Domain | Tables created | Backend | Frontend | Tests | Status |
|---|---|---|---|---|---|
| Geography (Phase 01) | `countries`, `atolls`, `islands`, `local_areas` | Models only (reference data); consumed by branches/profiles/property | none dedicated | `tests/Feature/Geography/` | Implemented |
| Branches (Phase 1) | `branches`, `branch_user`, `branch_service_areas` | Models, controllers, routes, service-area controller | `Pages/Branches/Index.vue`, `Show.vue` | `tests/Feature/Branch/` | Implemented |
| Identity and portal profiles (R1) | `property_types`, `identity_registry`, rebuilt `owner_profiles` and `client_profiles`, `client_preferences` + 3 preference pivots | Models, `IdentityVault`, `ProfileLifecycle`, controllers, routes | `Pages/Profiles/Owners/*`, `Pages/Profiles/Clients/*` | `tests/Feature/Profiles/` | Implemented |
| Property foundation (R2) | `workspace_sequences`, `properties`, `property_units`, `property_registrations`, `property_registration_history`, `property_ownerships`, `property_management_agreements`, `property_media` | Models, enums, `PropertyLifecycle`, `BranchResolver`, `ReferenceAllocator`, controllers, routes, policies | `Pages/Properties/Index.vue`, `Show.vue`, `Registrations/Index.vue`, `Show.vue` | `tests/Feature/Property/` | Implemented |
| Listings (R3) | `property_listings`, `listing_status_history` | Models, enums, `ListingLifecycle`, `ListingPolicy`, module row, seeder | **None** (R3-D2: no controllers or pages) | `tests/Feature/Listings/` | Partially implemented |

### 3.3 Seeded roles (`RoleAndPermissionSeeder`)

`Admin`, `Editor`, `User`, `Branch Manager`, `Staff`, `Receptionist`, `Owner`, `Client`.
Workspace permissions cover dashboard, profile, files, branches, owner/client profiles, sensitive owner data, properties and listings. Owner and Client have only `view dashboard` and `manage profile`; their domain access is self-service through identity-based policies.

### 3.4 Branch-level access (UD-01)

No branch-level query restriction exists for Branch Managers or Staff. R2-D1 and R3-D1 record that branch-level authorization is deferred and that `branch_id` is stored so it can be added later. All domain queries are workspace-scoped. **Status: Unclear / deferred design decision.**

---

## 4. Conflicts and superseded content found in existing docs

| # | Conflict | Sources | Disposition used in this package |
|---|---|---|---|
| C1 | Phase 2 doc says profiles are global and cascade on user delete. R1 rebuild makes them workspace-scoped with RESTRICT user FK. | `docs/phases/phase_2/roles-and-profiles.md` vs `docs/phases/phase_02_profiles/profiles.md` and migrations `2026_06_08_*` | R1 design is current. The Phase 2 schema section is **Deprecated**. |
| C2 | Creator blueprint used `districts` / `client_preferred_districts`; Phase 01 uses `islands` / `local_areas`. | `SCHEMA-RECONCILIATION.md` §3 | Geography model is current; districts design is **Deprecated**. |
| C3 | Role specs describe `/owner`, `/client`, `/staff`, `/receptionist`, `/branch-manager` dashboards and many pages. Code has only `/dashboard`, `/home`, `/admin/*`, and module pages under `/w/{workspace}/*`. | `docs/role_requirements/*.md` vs `routes/` and `resources/js/Pages/` | Role specs are requirements, **Planned**. |
| C4 | Role specs use single-owner property model ("my properties" on owner profile). R2 uses dated multi-owner `property_ownerships` and no owner column on `properties`. | `docs/role_requirements/owner-dashboard.md` vs `docs/phases/phase_03_properties/properties.md` | R2 schema is current; single-owner design is **Deprecated**. |
| C5 | Role specs ask for property availability toggle and rent/status badges. R2/R3 separate unit condition, publication status and listing availability; no owner write path exists for listing availability in R3. | Role specs vs `app/Domains/Listings` | R3 state model is current. Owner availability control is **Planned / Partially implemented**. |
| C6 | Role specs and assignment ask for amenities. Reconciliation marks `property_amenities` as not required. | `SCHEMA-RECONCILIATION.md` §4.C | No amenity tables. Assignment feature is **Unclear / Planned**. |
| C7 | `docs/database_schema/IMPLEMENTATION-ROADMAP.md` was moved to `docs/IMPLEMENTATION-ROADMAP.md` in the working tree. (Historical note: the roadmap file was later removed from the repository — `docs/decisions/DECISIONS.md` D-3.) | `git status` | Both paths point to the same roadmap content. This package cites the root path. |
| C8 | Phase R3 code (listings) exists on branch named `hase03-r2-property-foundation` with commits `4b78add`, `5251d9f`, `b210876`. | `git log` | Listings are present in the audited tree. Branch naming is historical and does not change status. |

---

## 5. Approved design not yet implemented (R4–R9)

From the approved design documents (§2–§3 of the roadmap file, since removed; the design now lives in `docs/database_schema/SCHEMA-RECONCILIATION.md` §4 and the phase logs). These were **Planned** at audit time and have since been implemented (see `docs/phases/*/PHASE-LOG.md`).

| Phase | Planned domain | Planned new tables |
|---|---|---|
| R4 | Client acquisition and matching | `client_inquiries`, `inquiry_status_history`, `match_runs`, `property_matches`, `rental_applications`, `application_status_history` |
| R5 | Viewings and feedback | `viewings`, `viewing_status_history`, `viewing_feedback_categories`, `viewing_feedback`, `viewing_feedback_reasons` |
| R6 | Leases and contractual records | `leases`, `lease_status_history`, `lease_parties`, `lease_documents`, `lease_signatures` |
| R7 | Financial management | `rent_schedules`, `payments`, `payment_allocations`, `security_deposits`, `deposit_transactions`, `management_fees`, `owner_payouts`, `owner_payout_items`, `owner_payout_status_history` |
| R8 | Maintenance and communication | `maintenance_requests`, `maintenance_status_history`, `maintenance_updates`, `maintenance_costs`, conversation extension columns, `notification_delivery_logs` |
| R9 | Final integrity validation | No new tables; cross-domain integration tests and docs status pass |

The same roadmap lists the planned permissions for each phase and the integrated demo dataset.

---

## 6. Assignment requirements trace to current state

| Requirement | Evidence/status |
|---|---|
| Role-specific registration (Owner/Client) | Implemented in `CreateNewUser`; staff provisioned by admin. |
| MFA | Implemented (Fortify TOTP, confirmation; mandatory for admin/branch-manager roles when `require_2fa_for_admins` is on via `EnsureTwoFactorConfirmed`). Scope is TOTP, not SMS MFA. |
| Profile management | Implemented for users and for owner/client profiles. |
| Branch segmentation (office structure) | Implemented as branch entities and service areas. Automatic branch matching on property submission exists (`BranchResolver`). Branch-level visibility restriction is not implemented. |
| Property listing and availability | Listing backend implemented; HTTP/UI and owner control are planned. |
| Property verification | Backend implemented (`Properties/Registrations` UI). |
| Client search / lease terms | Search scope exists on the model; search page, lease terms and applications are planned. |
| Viewing feedback / viewings | Planned R5. |
| Leases, deposit, payment method, digital sign-off, lease timeline | Planned R6/R7. |
| Earnings view | Planned R7. |
| Communication hub | Generic chat exists (off by default). Business-context mediated messaging is planned R8. |
| Maintenance requests | Planned R8. |
| FR-1 lease contract staff ID/date/duration | Planned R6 (`leases.executing_staff_user_id`, dates, duration fields). |
| FR-2 SMS/email alerts | Planned. Only generic notifications exist; no SMS channel and no lease/rent/maintenance events. |

---

## 7. What the audit does not cover

- No test suite, migration or build was executed for this package. Status relies on code presence and the phase-log evidence.
- The production database was not inspected. Table definitions come from migrations.
- `docs/project_docs.zip` was not opened; it is a pre-existing untracked archive.
- The superseded `docs/first_init_docs/architecture/*.md` files were not used as authority where they conflict with current code or phase docs. They predate the housing domain modules.
