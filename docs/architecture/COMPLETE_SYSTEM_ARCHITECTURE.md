# Housing_4_Raajje — Complete System Architecture

> **Single-source architecture document for the property management system, covering the full intended system as specified in the client assignment (`docs/assignment/Assignment_Descriptions.docx`) and the design corpus, cross-checked against the actual code on `dev`.**
>
> | | |
> |---|---|
> | **Inspected repository** | `github.com/ibrahimwaseem2025/property_management_system`, branch `dev` |
> | **Baseline commit** | `3149ca85677ef4f5fcbd78d44b9a5963d0404f16` ("del phase logs and + architecture files", 2026-12-22) |
> | **Canonical baseline recorded in repo** | `origin/dev @ a4234f3` (`docs/decisions/DECISIONS.md` D-2) |
> | **Inspection method** | Full source traversal: 124 migrations, 27 `app/Domains/*` modules, routes, middleware, services, policies, jobs, seeders, 62 Vue pages, all `docs/**`; claims below cite concrete file paths |
> | **Verification evidence** | 1,418 Pest `it()` calls in `tests/`; PostgreSQL 17 verification recorded in `docs/updates/2026-12-19-postgresql-17-verification.md` (1,153 passed / 4,673 assertions on PG 17.5) |

### Status vocabulary used throughout

| Label | Meaning |
|---|---|
| **Implemented** | Code, HTTP surface, UI and tests all exist on `dev`. |
| **Backend-complete** | Models, services, policies, migrations and tests exist, but there is **no HTTP route/controller** (`app/Domains/<X>/Http` absent) and no Vue page. |
| **HTTP-complete (no UI)** | Backend + HTTP controllers/routes exist, but no Vue page is wired. |
| **Planned** | Fully designed in the architecture corpus (schemas, state machines, permissions defined) but not started or partially started on `dev`. |
| **Proposed** | Assignment-intent only; either **descoped** by `DECISIONS.md` §3 (pending UD-19) or has no approved design. |
| **Blocked** | Implementation seams exist but an external decision prevents completion (e.g. UD-11 SMS provider). |

Nothing in this document is invented: every table, status, rule and diagram element traces to a migration, a service class, a policy, a route or a document in the repository. Where documents conflict, the conflict is **recorded, not silently resolved** — see §16 (Consistency verification).

---

## 1. Executive summary

Housing_4_Raajje is a Maldivian property-management firm operating from three branches — **Branch 1 Malé, Branch 2 Hulhumalé, Branch 3 Villingili** — with ~20 staff, matching property owners who monetise furnished apartments with clients seeking verified fixed-term accommodation. The assignment specifies digitising the paper workflows into a **multi-tenant web application** with role-based access control for six roles (System Administrator, Branch Manager, Property Specialist/Staff, Receptionist, Property Owner, Client).

The repository implements that intent as a **Laravel 13 modular monolith** (PHP 8.5, `app/Domains/*`, 27 domain modules) with a **Vue 3 + Inertia 3 + TypeScript** SPA front end, a **single shared PostgreSQL 17 database with row-level workspace tenancy** plus a second, deliberately separate **branch-level authorization boundary** (`BranchAccess`, UD-01 approved), strict **service-enforced lifecycle state machines** for every business entity, an **append-only financial ledger** with two-sided allocations, **versioned immutable lease contracts with dual digital sign-off**, an **encrypted identity registry** (AES-256-GCM + HMAC blind index), and a **delivery-logged notification pipeline** (FR-2 email path live; SMS path blocked on provider choice, UD-11).

Current delivery state on `dev`: platform (auth, workspaces, RBAC, files, chat, notifications, admin) and housing phases **R1–R5 backend are implemented** (geography, branches, profiles/identity, property registration→approval, listings); **Listings gained its HTTP surface in H3-1** (commit `e2ad98f`) but has no Vue pages yet; **Acquisition, Viewings, Leases, Finance and Maintenance are backend-complete** (models, services, policies, 1,418 tests) with **no HTTP layer or UI yet** — the remaining W3 "backend HTTP surfaces" work recorded in `CHANGELOG.md` has only partially landed. Role-specific portals (`/owner`, `/client`, `/staff`, `/manager`, `/receptionist`) and the FR-2 SMS channel are still planned/proposed.

---

## 2. The intended system (assignment source of truth)

This section is a faithful extraction of `docs/assignment/Assignment_Descriptions.docx` — the client's specification of what the **complete system must ultimately be**. Everything later marked Proposed descopes from this section.

### 2.1 Mission and problem statement

Digitise Housing_4_Raajje's paper-based operations (staff provisioning, apartment registrations, client onboarding, lease tracking) across Malé, Hulhumalé and Villingili into an integrated, multi-tenant web platform. The assignment names four bottlenecks to solve:

1. **High administrative burden on owners** — owners need a direct channel to list units, track occupancy and monitor rental income.
2. **Inefficient client discovery** — clients need dynamic search/filtering by room count, geography and budget cap.
3. **Operational silos** — with ~20 staff across three branches, the system must record which staff member registered an apartment or managed a client, enabling branch-level performance reporting.
4. **Lack of granular access control** — managerial actions (e.g. salary/financial oversight) must be separated from front-desk tasks.

### 2.2 Intended roles (RBAC across three umbrellas)

| Umbrella | Role (assignment name) | Intent |
|---|---|---|
| Internal | **System Administrator** | Full unrestricted access; configurations, master data, audit logs, database backups, staff provisioning. |
| Internal | **Branch Manager** | Regional control of one branch; staff performance, regional financial/occupancy reports, escalated disputes. |
| Internal | **Staff / Property Specialist** | Primary operational tier: vet apartment registrations and client applications, manage viewings, execute leases. |
| Internal | **Receptionist / Front Desk** | Initial inquiries, schedule appointments/viewings, update basic contact profiles, route support tickets. |
| External | **Property Owner** | List properties, track rental income, view active lease states, interact on maintenance/contracts. |
| External | **Client (Tenant)** | Browse inventories by preferences, submit applications, sign digital leases, track payments, log maintenance. |

### 2.3 Intended core features

- **Authentication** — universal identity gateway; separate registration workflows for owners and clients (staff enrollment **restricted to admin provisioning**); profile self-management (owner: National ID/Passport, bank details for payouts; client: demographics, max-rent preference); **MFA mandatory for administrative roles**, optional for external users.
- **Owner portal** — digital apartment registration form (type, room count, address incl. house/plot name and goalhi, target monthly rent; auto-tagging of owner's verified phone; **automatic branch matching from the district input**); availability toggle (Available / Rented / Under Maintenance) with lease linkage; property dashboard (**total view counter**, **aggregated rejection reasons** — e.g. "70% indicated 'Little Expensive'", anonymised viewing timeline); earnings & payout dashboard with downloadable statements.
- **Client portal** — smart property search engine (rooms, budget cap, location); lease term configuration (monthly → multi-year); **communication hub** with staff-mediated messaging.
- **Staff dashboard** — centralized verification queue; **branch-level segmentation** (Branch 1/2/3); **automated lease matchmaker** against client Max-Rent Preference and desired location; viewing log & feedback tracker (viewing date, staff verification status, standardized feedback metric such as "Little expensive" / "Too far from work"); client engagement history visible to owners.
- **Lease execution & financial booking** — advance payment/security deposit capture, payment method selection, **dual digital sign-offs** (client + owner), lease timeline engine (exact rent start date, multi-year expiration calculation).
- **Functional requirements**
  - **FR-1 (Lease Creation)** — a legally binding digital contract when staff processes a match, logging **executing staff ID, date and fixed duration**.
  - **FR-2 (Automated Notifications)** — automated alerts **via SMS or email** for lease renewals due, rent payments processed, and new maintenance requests.

### 2.4 Intended system documents (assignment deliverables)

The assignment also requires a documentation package (conceptual diagram, data dictionary, relational schema, use-case tabulations, Scrum logs, screenshots) — repository status per `docs/architecture/assignment-evidence-status.md`: A–D are written (`docs/architecture/assignment-report-a…d-*.md`); **E (Scrum logs): Missing — must be provided by the team**; **F (screenshots): partially available** (4 PNGs in `docs/screenshots/`); prototype approval **not evidenced** (UD-19 open).

---

## 3. System context — overall architecture

### 3.1 Intended actor ↔ surface mapping

| Actor | Intended portal | Current surface on `dev` | Status |
|---|---|---|---|
| System Administrator | `/admin` platform administration | `/admin/*` (17 admin pages) + workspace `Admin` role surfaces | **Implemented** |
| Branch Manager | `/manager` branch dashboard | Branches module pages, verification/approval permissions, `BranchAccess` scoping (no `/manager` dashboard page) | **Partially implemented** |
| Staff / Property Specialist | `/staff` task hub | Verification queue via `Properties/Registrations/*` pages; R4–R8 backend services (no HTTP/UI) | **Partially implemented** |
| Receptionist | `/receptionist` inquiry desk | View-only profile/property permissions; inquiries backend-complete (no HTTP/UI); tickets **Proposed (descoped)** | **Partially implemented** |
| Property Owner | `/owner` portal | Self-registration, profile, property registration submission (no owner portal pages) | **Partially implemented** |
| Client (Tenant) | `/client` portal | Self-registration, profile + preferences; marketplace JSON API exists (`ClientListingController`), no search UI | **Partially implemented** |

### 3.2 Diagram 1 — Overall system architecture

```mermaid
flowchart TB
    B["Browser client<br/>Vue 3 + Inertia 3 + TypeScript SPA<br/>(Command design system, Pinia, i18n en/no)"]
    B2["Realtime channel<br/>Laravel Echo over Pusher protocol"]
    N["Nginx + php-fpm 8.5<br/>Laravel 13 HTTP kernel<br/>(single app container, supervisord)"]

    subgraph Kernel["Global middleware pipeline"]
        MW1["RequestId + SecurityHeaders"]
        MW2["web group: SetLocaleFromUser<br/>HandleInertiaRequests<br/>EnsureUserIsNotBanned<br/>EnforceAppSettings<br/>EnsureTwoFactorConfirmed"]
        MW3["ResolveWorkspace / BindDefaultWorkspace"]
    end

    subgraph Modules["Modular monolith — app/Domains (27 modules)"]
        DOM1["Platform: Access, Auth, Users,<br/>Workspaces, Modules, Settings,<br/>Files, Chat, Notifications,<br/>Operations, Profiles"]
        DOM2["Housing: Geography, Branches,<br/>Property, Listings, Acquisition,<br/>Viewings, Leases, Finance, Maintenance"]
        DOM3["Lifecycle services<br/>8 state machines + ledger writers"]
    end

    subgraph Data["Data & infrastructure"]
        PG[("PostgreSQL 17 — single shared DB<br/>row-level workspace tenancy<br/>95 tables, 8 partial unique indexes,<br/>18 CHECK constraints, 40+ composite FKs")]
        RD[("Redis 7 — cache, queue,<br/>sessions, permission cache, locks")]
        FS[("Private local disk —<br/>file_items, media, backups")]
    end

    subgraph External["External systems"]
        SMTP["SMTP mailer<br/>(Mailpit in dev)"]
        GOT["Gotenberg — contract PDF engine"]
        REVERB["Laravel Reverb — websocket server"]
        HORIZON["Horizon — queue workers + Pulse metrics"]
        SMS["SmsGateway contract<br/>NO provider bound (UD-11 Blocked)"]
    end

    B -->|Inertia requests| N
    B2 <-->|websocket| REVERB
    N --> MW1 --> MW2 --> MW3 --> DOM1
    MW3 --> DOM2
    DOM1 --> DOM3
    DOM2 --> DOM3
    DOM3 --> PG
    DOM1 --> PG
    PG -.-> RD
    N -.-> HORIZON --> PG
    DOM3 --> SMTP
    DOM3 --> GOT
    DOM3 -.->|"FR-2 SMS (blocked)"| SMS
    REVERB --> RD
```

**External provider decisions** (`docs/decisions/DECISIONS.md`, `docs/architecture/02-conceptual-and-domain-model.md`): SMTP and Reverb implemented; **SMS provider not chosen (UD-11 Blocked)**; **payment gateway not chosen**; **e-signature provider not chosen** — lease signatures are typed-name/file evidence with SHA-256 hash binding, *not* a qualified e-signature certificate.

---

## 4. Technology stack (verified against `composer.json`, `package.json`, `Dockerfile`, `docker-compose.yml`)

| Layer | Technology | Version pin | Evidence |
|---|---|---|---|
| Language / framework | PHP / Laravel | `^8.5` / `^13.0` | `composer.json:5-6` |
| Front-end framework | Vue 3 + Inertia 3 + TypeScript | `^3.5.32` / `^3.0.3` / `^6.0.2` | `package.json` |
| Styling / UI kit | Tailwind CSS 4 + PrimeVue 4 (Aura preset) + lucide icons | `^4.0.0` / `^4.5.4` | `package.json`, `resources/js/app.ts` |
| Charts | ApexCharts via `vue3-apexcharts`, lazy-loaded through `Command/LazyChart.vue` | `^5.10.6` | `package.json`, `Admin/Overview.vue` |
| State / realtime / i18n | Pinia (+ persisted state), Laravel Echo + pusher-js over **Laravel Reverb**, vue-i18n (en + no) | — | `package.json`, `resources/js/bootstrap.ts` |
| Auth | Fortify (registration, reset, verification, 2FA confirm+confirmPassword), Sanctum tokens, Socialite (google, github), lab404 Impersonate | `^1.36` / `^4.3` / `^5` | `composer.json`, `config/fortify.php` |
| RBAC | Spatie Laravel Permission **teams enabled**, `team_foreign_key = team_id` (= workspace id) | `^8.0` | `config/permission.php`, `WorkspaceContext::set()` |
| Database | **PostgreSQL 17** production; **SQLite** for the default test engine | — | `config/database.php`, `phpunit.pg.xml`, `docs/updates/*postgresql*` |
| Cache / queue / sessions | Redis 7 (5 roles: cache, queue, sessions, permission cache, locks); Horizon dashboard gated to super admins | `^5.45` | `docs/architecture/supplements/container-and-deployment.md`, `Operations/Providers/HorizonServiceProvider.php` |
| Observability | Sentry, Laravel Pulse, opcodesio Log Viewer, Spatie Activity Log (`activity_log` + nullable `workspace_id`) | — | `bootstrap/app.php`, `composer.json` |
| Documents / files | Spatie Media Library, pbmedia Laravel-FFMpeg, **Gotenberg** PDF engine (prod) / `LocalContractPdfEngine` (local/testing), exiftool metadata extraction | — | `app/Providers/AppServiceProvider.php`, `config/files.php` |
| Backups | Spatie Laravel Backup — `backup:clean` 01:30, `backup:run` 02:00, `backup:monitor` 06:00 daily | `^10.2` | `routes/console.php` |
| Testing | **Pest v4** (1,418 `it()` calls; 174 Feature files + 4 Unit) + **Vitest** (54 frontend specs; docs record 252 passed) + `phpunit.pg.xml` PG suite + 5 schema-integrity suites | `^4.4` | `tests/`, `docs/updates/2026-12-19-remediation-test-coverage.md` |
| Quality gates | Pint, Larastan (`phpstan.neon`), vue-tsc, Husky + lint-staged | — | repo root |
| Containers | Docker: one `app` container (nginx, php-fpm, vite, reverb, horizon, scheduler, pulse under supervisord; `inertia-ssr` autostart off), `postgres:17-alpine`, `redis:7-alpine`, Mailpit (dev), `gotenberg:8` | — | `Dockerfile`, `docker-compose.yml`, supplement S1 |

---

## 5. Application architecture — modular monolith and request lifecycle

### 5.1 Domain module map (`app/Domains/*`)

| Module | Owns | HTTP surface |
|---|---|---|
| `Access` | Spatie Role/Permission models (pinned to central connection) | `/admin/roles`, `/admin/permissions` |
| `Auth` | Fortify actions, Socialite, DevLogin | `/login`, `/register`, OAuth |
| `Users` | User, UserSetting, PersonalAccessToken; ban/2FA/quota admin | `/admin/users`, `/profile`, `/u/{public_id}` |
| `Workspaces` | Workspace, WorkspaceInvitation, `WorkspaceContext`, `WorkspaceMembership`, `CreateWorkspace` action, onboarding | `/w/{workspace}`, `/admin/workspaces` |
| `Modules` | Module registry, feature overrides, `make:module` scaffolder | `/admin/modules`, workspace module settings |
| `Settings` | AppSetting singleton, per-user settings | `/admin/app-settings` |
| `Files` | FileItem/FileShare/CompanyFileLink, quotas, previews, trash, shares | `/files`, `/files/company`, `/share/*` |
| `Chat` | Conversation/Message, `MediatedConversationService` (BR-84) | `/chat` (gated `chat.enabled`) |
| `Notifications` | DeliveryLogger, DeliveryLog, EmailTemplate, MailLayout, MailSetting, SMS contract | `/notifications`, `/admin/mail` |
| `Operations` | Health checks, PingJob/PingEvent, monitoring, backups, storage dashboard, impersonation | `/admin/*` |
| `Geography` | Country, Atoll, Island, LocalArea (global reference data) | — (models only) |
| `Branches` | Branch, BranchServiceArea, `BranchAccess` (UD-01), `BranchResolver` | `module:branch` routes |
| `Profiles` | OwnerProfile, ClientProfile, IdentityRegistry, ClientPreference, `ProfileLifecycle`, `IdentityVault` | `module:owner_profile`, `module:client_profile` |
| `Property` | PropertyRegistration, Property, PropertyUnit, PropertyOwnership, PropertyManagementAgreement, PropertyMedia, `PropertyLifecycle`, `ReferenceAllocator` | `module:properties` |
| `Listings` | PropertyListing, ListingStatusHistory, `ListingLifecycle` | `module:listings` (H3-1) |
| `Acquisition` | ClientInquiry, RentalApplication, PropertyMatch, MatchRun, `InquiryLifecycle`, `ApplicationLifecycle`, `MatchmakerService`, `RunMatchmakerJob` | **none** (backend-complete) |
| `Viewings` | Viewing, ViewingFeedback(+Categories/Reasons), `ViewingLifecycle`, `OwnerInsightsQuery` (UD-17) | **none** (backend-complete) |
| `Leases` | Lease, LeaseDocument, LeaseSignature, LeaseParty, LeaseStatusHistory, `LeaseLifecycle`, `ContractGenerator`, `SignatureService`, PDF engines | **none** (backend-complete) |
| `Finance` | RentSchedule, Payment, PaymentAllocation, SecurityDeposit, DepositTransaction, ManagementFee, OwnerPayout(+Items/History), ledger writers | **none** (backend-complete) |
| `Maintenance` | MaintenanceRequest/Updates/Costs/StatusHistory, `MaintenanceLifecycle` | **none** (backend-complete) |

Every domain model that carries `workspace_id` uses the `BelongsToWorkspace` trait (54 files) — a global scope that filters all queries to the active workspace and stamps it on create.

### 5.2 Diagram 6 — Backend request lifecycle

```mermaid
sequenceDiagram
    participant R as Request
    participant G as Global middleware
    participant W as web group middleware
    participant WS as ResolveWorkspace
    participant C as WorkspaceContext
    participant RT as Router + module gate
    participant CL as Controller
    participant FR as FormRequest validation
    participant PL as Policy (Gate)
    participant SV as Lifecycle service
    participant DB as PostgreSQL
    participant EV as Broadcast / queue

    R->>G: 1 RequestId + SecurityHeaders (prepended)
    G->>W: 2 SetLocaleFromUser<br/>HandleInertiaRequests<br/>EnsureUserIsNotBanned<br/>EnforceAppSettings<br/>EnsureTwoFactorConfirmed
    W->>WS: 3 /w/{workspace} slug lookup
    WS->>WS: reject inactive workspace (403)<br/>verify membership (super admin bypass)
    WS->>C: 4 WorkspaceContext::set()=<br/>PermissionRegistrar::setPermissionsTeamId
    C->>RT: 5 module:{name} / workspace.admin / role gates
    RT->>CL: 6 dispatch
    CL->>FR: 7 authorize + validate
    FR->>PL: 8 policy check<br/>(+ BranchAccess on staff paths)
    PL->>SV: 9 lifecycle/service call
    SV->>DB: 10 transaction:<br/>state transition + append-only history row<br/>+ reference allocation (workspace_sequences)
    SV->>EV: 11 ResourceChanged ping (opt-in)<br/>or queued job (previews, matchmaker)
    EV->>DB: delivery log / activity_log (workspace stamped)
    SV-->>CL: typed exception -> 422 on illegal transition
    CL-->>R: Inertia response (shared props refreshed)
```

Key lifecycle services, one per business state machine (all enforce a transition map, write an append-only `*_status_history` child row, and throw a typed `Invalid*Transition` → HTTP 422):

| Service | Machine | States (exact enum values) |
|---|---|---|
| `Property\PropertyLifecycle` | ST-01 registration | `draft → submitted → under_review → changes_requested / approved / rejected / withdrawn` |
| `Listings\ListingLifecycle` | ST-02 publication | `draft → pending_approval → published → suspended / withdrawn / expired`; availability `available / reserved / rented / under_maintenance / unavailable` |
| `Acquisition\InquiryLifecycle` | ST-03a | `new → assigned → in_progress → converted / closed` |
| `Acquisition\ApplicationLifecycle` | ST-03b | `draft → submitted → under_review → additional_information_required → approved / rejected / withdrawn → converted_to_lease` |
| `Viewings\ViewingLifecycle` | ST-04 | `scheduled → confirmed → completed / cancelled / no_show / rescheduled` |
| `Leases\LeaseLifecycle` | ST-05 | `draft → awaiting_signatures → partially_signed → active → expiring → expired / terminated / cancelled` |
| `Profiles\ProfileLifecycle` | — | owner `pending → active / suspended`; client `pending → active / inactive / blocked` |
| `Maintenance\MaintenanceLifecycle` | ST-07 | `submitted → triaged → assigned → in_progress → resolved → closed / cancelled` |
| `Finance\PayoutCalculator` | payout | `calculated → approved → paid / void` |
| `Finance\*` writers | money | payments/allocations/deposit transactions are **append-only** — no lifecycle reversal in place; corrections are new rows (`payment`, `reversal`, `refund`) |

---

## 6. Multi-tenancy and access control architecture

The system has **three deliberate, separate security boundaries** (quote from `app/Domains/Branches/Services/BranchAccess.php` header — UD-01, approved 2026-12-19, shipped as H2-1 commit `6bfd6ec`):

1. **Workspace tenancy** (row-level, database-enforced). One shared PostgreSQL database. `ResolveWorkspace` middleware resolves `/w/{workspace}` slugs, verifies membership, and activates `WorkspaceContext`, which (a) sets Spatie's permissions team id and (b) activates the `BelongsToWorkspace` global scope on every scoped model. Cross-workspace references are physically impossible: parent tables carry `UNIQUE(workspace_id, id)` anchors and child tables carry **composite foreign keys** `(workspace_id, parent_id) → parent(workspace_id, id)` (40+ such edges; verified by `tests/Feature/Integrity/CompositeForeignKeyCatalogTest`).
2. **Branch isolation** (application-enforced). `BranchAccess::branchIdsFor()` returns `null` (no restriction) for super admins and workspace `Admin` role holders, and a **deny-by-default allow-list** (possibly empty) for staff — derived server-side from the `branch_user` pivot; no frontend-supplied branch id is ever trusted. Owner/Client access is identity-based and never routed through this layer. Currently wired into `PropertyPolicy`, `ListingPolicy`, `ClientInquiryPolicy`, `ListingController`, `PropertyController` (verified by `grep -rln BranchAccess app`).
3. **Identity-based self-service** for Owner/Client (`viewOwn`/`isOwn` policy paths) that bypasses the branch gate entirely.

### 6.1 Role and permission model

- **Seeded roles** (`database/seeders/RoleAndPermissionSeeder.php`): workspace role **templates** with `team_id = null` — `Admin`, `Editor`, `User`, `Branch Manager`, `Staff`, `Receptionist`, `Owner`, `Client`. Per-workspace assignment rows in `model_has_roles` stamp `team_id = workspace.id` (`WorkspaceMembership::assignableRoles()`).
- **42 seeded workspace-scoped permissions**, flat verb-phrase names, e.g. `view dashboard`, `manage workspace users`, `manage branches`, `view owner profiles`, **`view owner sensitive data`**, `manage owner profiles`, `view client profiles`, `manage client profiles`, `view properties`, `manage properties`, `verify properties`, `view listings`, `manage listings`, `publish listings`, `view inquiries`, `manage inquiries`, `manage matches`, `manage applications`, `manage viewings`, `record viewing feedback`, `view leases`, `manage leases`, `approve leases`, `view finance`, `record payments`, `manage allocations`, `manage deposits`, `manage fees`, `approve payouts`, `view maintenance`, `manage maintenance`, `record maintenance costs`.
- **Four-eyes separation** (UD-06): `Staff` role deliberately lacks `approve leases`, `approve payouts` and `publish listings` — those belong to `Admin` / `Branch Manager` only.
- **Super admin is a column, not a role**: `users.is_super_admin` + `Gate::before` bypass (Spatie's team schema cannot represent global role assignments). Grantable platform capabilities (e.g. `manage_email_templates`) live in `users.platform_permissions` JSON.
- **MFA policy**: `EnsureTwoFactorConfirmed` enforces confirmed TOTP for super admins and holders of `Admin`/`Branch Manager` **when** the `require_2fa_for_admins` AppSetting is enabled. The assignment says "MFA mandatory for administrative roles"; `docs/role_requirements/authentication-spec.md` says "all staff roles" — implemented scope is narrower and registered as open decision **U3** (§16, I-5).

### 6.2 Diagram 2 — Database and multi-tenancy architecture

```mermaid
flowchart TB
    subgraph Central["Central / global tables (no workspace_id)"]
        U["users (is_super_admin,<br/>platform_permissions, 2FA,<br/>ban, storage_used_bytes)"]
        GEO["countries · atolls · islands ·<br/>local_areas · property_types"]
        VOC["viewing_feedback_categories<br/>PRICE_HIGH, LOCATION_FAR,<br/>ROOM_SIZE, CONDITION,<br/>FURNISHING, OTHER"]
        MOD["modules registry +<br/>app_settings · mail_settings ·<br/>email_templates · mail_layouts"]
        CHAT["conversations · messages<br/>(kind internal / mediated)"]
        FW["sessions · cache · jobs ·<br/>failed_jobs · personal_access_tokens"]
    end

    subgraph W["workspace-scoped tables (workspace_id + UNIQUE(workspace_id,id) anchor)"]
        WS["workspaces (slug unique)<br/>workspace_user pivot<br/>workspace_module_features<br/>workspace_sequences"]
        BR["branches (slug, name unique per ws)<br/>branch_user pivot<br/>branch_service_areas"]
        ID["identity_registry<br/>(encrypted id_number_encrypted,<br/>HMAC id_hash blind index)"]
        PPL["owner_profiles · client_profiles ·<br/>client_preferences"]
        PR["properties · property_units ·<br/>property_registrations(+history) ·<br/>property_ownerships ·<br/>property_management_agreements ·<br/>property_media"]
        LS["property_listings(+history)"]
        ACQ["client_inquiries(+history) ·<br/>rental_applications(+history) ·<br/>match_runs · property_matches"]
        VW["viewings(+history) ·<br/>viewing_feedback(+reasons)"]
        LE["leases(+history) · lease_parties ·<br/>lease_documents · lease_signatures"]
        FIN["rent_schedules · payments ·<br/>payment_allocations · security_deposits ·<br/>deposit_transactions · management_fees ·<br/>owner_payouts(+items/history)"]
        MT["maintenance_requests(+history) ·<br/>maintenance_updates · maintenance_costs"]
        FLS["file_items (personal/company,<br/>polymorphic owner) · file_shares ·<br/>company_file_links · storage_snapshots"]
        EQ["equipment · equipment_categories"]
        OPS["notification_delivery_logs<br/>(nullable ws) · activity_log<br/>(nullable ws)"]
    end

    ID -->|"composite FK (ws,id)"| PPL
    PPL -->|"composite FK"| BR
    PR -->|"composite FK"| BR
    LS -->|"composite FK x4"| PR
    ACQ -->|"composite FK"| LS
    VW -->|"composite FK"| LS
    LE -->|"composite FK; self-ref renewed_from"| LE
    FIN -->|"composite FK"| LE
    MT -->|"composite FK"| PR
    FLS --> WS
    EQ --> WS
    WS --> BR
    U -->|"workspace_user +<br/>model_has_roles(team_id)"| WS
    CHAT -.->|"context: property/application/<br/>lease/maintenance_request"| PR
```

**Integrity doctrine** (verified by the five R9 suites: `AnchorCoverageTest`, `ForeignKeyActionMatrixTest`, `OrphanCheckTest`, `PartialUniqueIntegrityTest`, `IndexSanityTest`):

- **8 partial unique indexes** (PostgreSQL, dual-engine SQLite triggers): `client_preferences_one_default_per_client`, `property_media_one_primary_per_property`, `rental_applications_one_open_per_client_unit` (**BR-33**), `leases_one_live_per_unit` (**BR-54**), `rent_schedules_one_live_per_period`, `management_fees_one_active_per_period`, `owner_payouts_one_live_per_period`, `payments_external_reference_dedup`.
- **18 CHECK constraints** (pgsql) + SQLite `RAISE(ABORT)` triggers: lease `end_date > start_date`, `duration_months ≥ 1`, payment `amount > 0`, deduction-requires-reason, ownership percentage 0–100, maintenance enum constraints, etc.
- **Append-only money**: `payments`, `payment_allocations` (reversals only), `deposit_transactions`, `owner_payout_items`, `*_status_history` — created-at-only tables; models throw on update/delete attempts (`PaymentRecorder` is the sole writer).
- **Race-free human references**: `workspace_sequences` counters per `(workspace, sequence_type)` with atomic increment; `ReferenceAllocator::MAX_ATTEMPTS = 5`; sequence types `property | listing | inquiry | application | viewing | lease | payment | deposit | payout`.
- **Sensitive data**: `identity_registry.id_number_encrypted` (AES-256-GCM via `IdentityVault`, dedicated `IDENTITY_ENCRYPTION_KEY`, HMAC-SHA256 `id_hash` blind index, `UNIQUE(workspace_id, document_type, id_hash)` anti-duplicate BR-16); owner bank fields hold vault ciphertext; every sensitive reveal writes a `sensitive_access` activity entry.

---

## 7. Domain architecture deep dives

Each domain below states what **the design corpus defines**, what **exists on `dev`** (with file evidence), and the rules that govern it. Business-rule IDs (BR-xx) are the identifiers used across `docs/database_schema/FINAL-INTEGRATED-SCHEMA.md`, `docs/architecture/05-cross-domain-workflows.md` and `docs/decisions/DECISIONS.md`.

### 7.1 Geography and branches — Implemented

- Global reference data: `countries` (ISO-2/ISO-3), `atolls` (19 Maldivian atolls seeded with Dhivehi names left NULL — never invented), `islands` (seeded: **Malé, Hulhumalé, Villingili**), `local_areas`, `property_types` (`apartment | flat | house | commercial_unit`) — `database/seeders/GeographySeeder.php`, `PropertyTypeSeeder.php`.
- `branches` are workspace-scoped with immutable slugs and unique `(workspace_id, slug)` / `(workspace_id, name)`; three seeded by `BranchSeeder` (Malé / Hulhumalé / Villingili). Staff assignment rides the `branch_user` pivot; a branch can declare a **service area** (`branch_service_areas` → islands).
- `BranchResolver` derives the serving branch for a property registration from island coverage (BR-20) and **refuses to guess on ambiguity** — the implemented counterpart of the assignment's "match to the nearest operational branch based on the district input".
- Authorization: `BranchAccess` (§6). `BranchController` supports archive/activate (archived branches refused for new registrations — BR-07), staff assignment and manager assignment.

### 7.2 People profiles and identity — Implemented

- `owner_profiles` (status `pending|active|suspended`; payout method `bank_transfer|cash`; **encrypted** `bank_account_number`/`payout_notes`; BR-14 gate on `phone_verified_at`), `client_profiles` (status `pending|active|inactive|blocked`; demographics incl. `date_of_birth` stored but deliberately **non-indexed** — BR-15; `max_rent_budget`), `client_preferences` (structured matching criteria; one default per client via partial unique).
- `identity_registry`: one row per identity document per workspace; **max one profile per identity** (unique `identity_registry_id` on both profile tables); dual owner+client profiles may share one identity row (AD-03).
- `IdentityVault` (AD-02): normalisation → AES-256-GCM encryption (dedicated key) → HMAC-SHA256 blind index for duplicate detection and lookup without decryption.
- Verification workflow: `ProfileLifecycle` transitions + `verified_by_user_id`/`verified_at`; sensitive data reveal is permission-gated (`view owner sensitive data`) and audited (`sensitive_access` activity entry).

### 7.3 Property registration → property asset — Implemented (ST-01)

Pipeline: owner submits `property_registrations` (draft) → staff review → **approve creates, in one transaction**: the `properties` row (with allocated `property_code`), the first `property_units` row (`A-1`), a `property_ownerships` row starting at 100% for the submitting owner, and back-links `approved_property_id`. Multi-unit and co-ownership are supported downstream (`property_units` unique `(workspace_id, property_id, unit_code)`; dated `property_ownerships` with percentage CHECK 0–100). `property_management_agreements` (`draft|active|terminated|expired`; fee `percentage|fixed_amount`) drive later fee calculation (UD-03 resolved). Soft delete applies to profiles/properties/units only (AD-07).

### 7.4 Diagram 3 — Property lifecycle (registration → asset → listing)

```mermaid
stateDiagram-v2
    direction TB
    state "Registration (ST-01)" as reg {
        [*] --> draft
        draft --> submitted: BR-14 owner phone verified<br/>branch derived (BR-20)
        submitted --> under_review
        under_review --> changes_requested
        under_review --> approved: atomic create:<br/>property + unit A-1 +<br/>100% ownership
        under_review --> rejected: reason recorded
        draft --> withdrawn
        submitted --> withdrawn
        changes_requested --> submitted
        approved --> [*]
    }
    state "Property + Unit operational axis" as ops {
        active_op: active
        active_op --> under_maintenance_op: under_maintenance
        under_maintenance_op --> active_op
        active_op --> inactive_op: inactive
        inactive_op --> active_op
        active_op --> retired: retired
    }
    state "Listing axes (ST-02)" as lst {
        publication: publication_status<br/>draft → pending_approval → published<br/>→ suspended / withdrawn / expired
        availability: availability_status<br/>available → reserved<br/>(application approval, R4)<br/>available → rented<br/>(lease activation, R6)
    }
    reg --> ops: approved
    ops --> lst: listing created per unit<br/>ownership + owner profile gates
```

**Three-state rule** (`FINAL-INTEGRATED-SCHEMA.md` §7): unit operational status = physical condition; listing availability = offer state (`rented` is set **only** by lease activation); occupancy is **never stored** — it is derived from an active lease. Availability writers: `reserved` ← application approval (R4), `rented`/`available` ← lease activation/termination (R6). No owner-facing toggle endpoint exists (§16, I-8).

Searchability: `PropertyListing::scopeSearchable` = `publication_status = published` ∧ `availability_status = available` ∧ not expired. Client discovery surfaces ride these rules (D-4: **no unauthenticated public marketplace**).

### 7.5 Acquisition: inquiries → matches → applications — Backend-complete (R4)

- `client_inquiries` capture portal and walk-in leads (`source` ∈ portal/walk_in/phone/web/other) with branch + assignee routing (AR-32); `InquiryLifecycle` machine `new → assigned → in_progress → converted|closed`.
- `MatchmakerService` + `RunMatchmakerJob`: recommendation engine that reads **only** `client_preferences.matchingCriteria()` (rent band, bedrooms, island) — **BR-15 forbids sex and date of birth as matching inputs**. Writes `match_runs` + `property_matches` (score + JSON reason); matches never reserve inventory. `PropertyMatchStatus`: `suggested → contacted / dismissed / converted`.
- `rental_applications`: **BR-33** partial unique enforces *one open application per client per unit* across `submitted|under_review|additional_information_required|approved`; `ApplicationLifecycle` machine ends in `converted_to_lease`. Status column widened to `varchar(50)` on pgsql to hold the 33-char `additional_information_required` (H1.5 fix).
- Approval of an application stamps the listing `reserved`.

### 7.6 Viewings and feedback — Backend-complete (R5)

- `viewings` link listing/property/unit/client/staff/inquiry with escort semantics: **BR-41** (schedule in the future) and **BR-42** (escort window / staff collision check). Machine: `scheduled → confirmed → completed | cancelled | no_show | rescheduled`.
- `viewing_feedback`: one per viewing (**BR-44**) with `interested` flag, `sentiment`, staff-private `comments`, owner-facing `owner_summary`, and standardized reasons pivoted to `viewing_feedback_categories` (seeded: `PRICE_HIGH, LOCATION_FAR, ROOM_SIZE, CONDITION, FURNISHING, OTHER` — the implemented counterpart of the assignment's "Little expensive"/"Too far from work" metrics).
- **Owner insights** (`OwnerInsightsQuery` — UD-17): the *only* read crossing the staff/owner privacy boundary; returns aggregates (viewing count, reason percentages, anonymised timeline) and enforces the minimum-cohort threshold `viewing_feedback_min_responses` (default **3**); raw client comments and names never reach owners.

### 7.7 Leases and contracts — Backend-complete (R6, FR-1)

- `leases` carry FR-1 fields: `executing_staff_user_id` (RESTRICT), execution date, fixed `duration_months`, `monthly_rent`, `advance_amount`, `security_deposit_amount`, `payment_frequency`, plus `council_registration_ref` (UD-10), `renewed_from_lease_id` self-reference (BR-59 renewal successor).
- **BR-52 four-eyes approval**: lease approval permission belongs to Admin/Branch Manager; `approved_by_user_id ≠ executing staff` (self-approval prevented).
- `ContractGenerator` produces **versioned immutable contract documents** (`lease_documents`: `terms_snapshot` JSON, `document_hash` SHA-256, unique `(lease_id, document_version)`, `is_final`); PDF rendering via the `ContractPdfEngine` seam (Gotenberg in prod, local engine in tests). **BR-55**: any post-draft change bumps the document version, voiding prior signatures — a signed contract can never silently change.
- `SignatureService` + `lease_signatures`: dual sign-off (owner + client) with `signature_method`, `typed_name`, `document_hash_at_signing`, IP/UA, `consent_text_version`; unique `(lease_document_id, signer_role)`. Completion sets `fully_signed_at` (**BR-56**), which is the activation gate.
- **Activation transaction** (`LeaseLifecycle`): lease → `active`, listing → `rented`, `security_deposits` row created, `rent_schedules` generated (**BR-70**: advance + monthly rent, full term or rolling top-up). **BR-54**: one live lease per unit (partial unique across `awaiting_signatures|partially_signed|active`).
- Renewal reminders: `leases:send-renewal-reminders` (scheduled 07:30 daily, **BR-85** de-dup via `renewal_reminder_sent_at`, 60/30-day windows from `app_settings`).

### 7.8 Finance — Backend-complete (R7)

- **Append-only cash ledger**: `payments` (`payment|reversal|refund`, amount always positive, unique receipt number per workspace, external-reference dedup, `proof_file_item_id`); `PaymentRecorder` is the only writer; corrections are new rows (NFR-D01).
- **Two-sided allocation** (BR-72/73): `payment_allocations` capped on both payment and schedule sides; `AllocationService` settles `rent_schedules` under row locks (`pending → partial → settled`, `void` excluded).
- **Deposit dual-ledger** (BR-74): `security_deposits` cached totals asserted against `deposit_transactions` (`received | deduction | refund | adjustment`; deduction requires reason; balance derived, never stored twice).
- **Agreement-driven fees** (UD-03/U5): `FeeCalculator` reads the property's *active* `property_management_agreements` (`percentage | fixed_amount`), snapshots the rate onto `management_fees`; no universal fee rate exists.
- **Owner payouts with four-eyes** (BR-77): `PayoutCalculator` produces monthly `owner_payouts` (header + `owner_payout_items`, each item exactly one of payment/fee) landing `calculated → approved → paid | void`; `OwnerStatementPayload` anonymises statements server-side (receipt references + amounts only; **no tenant names** — owner statements never expose client identity).
- Branch visibility for finance staff via `branchIdsFor` (**BR-77** ledger scopes) through the `branches()` relation on `User`.
- Scheduling: `finance:generate-schedules` (daily 02:10, horizon top-up, `--dry-run`), `finance:calculate-payouts` (monthly on the 1st, 05:00).

### 7.9 Maintenance — Backend-complete (R8)

- ST-07 machine `submitted → triaged → assigned → in_progress → resolved → closed | cancelled` with `category` (`plumbing|electrical|appliance|structural|furniture|other`) and `priority` (`low|normal|high|urgent`) enum CHECKs.
- **BR-82 visibility**: `maintenance_updates` carry `visibility` (`public|internal`) plus `is_owner_visible`/`is_client_visible` request flags; internal updates never surface to externals.
- **Four-eyes costs** (UD-06): `maintenance_costs` with `recorded_by` and `approved_by` RESTRICT actors; self-approval prevented.
- Reporters: client with active lease, owner, or staff; FR-2 notifications on submission (`MaintenanceSubmittedNotification`).

### 7.10 Diagram 4 — Client journey (intended end state; realised parts marked)

```mermaid
flowchart TB
    REG["Self-register as Client<br/>account_type=client<br/>(Implemented - Fortify +<br/>WorkspaceMembership)"]
    PROF["Profile + preferences:<br/>max rent, bedrooms, island,<br/>furnished<br/>(Implemented - client_preferences)"]
    SEARCH["Browse published listings<br/>location + budget + rooms<br/>(Backend HTTP: ClientListingController;<br/>search UI: Planned, no public marketplace D-4)"]
    INQ["Submit inquiry<br/>(Backend-complete R4)"]
    MATCH["Receive matches<br/>rent band + bedrooms + island only<br/>BR-15 forbids sex/DOB<br/>(Backend-complete R4)"]
    VIEW["Book + attend viewing<br/>confirm / reschedule / cancel<br/>(Backend-complete R5)"]
    APP["Submit application<br/>one open per client per unit BR-33<br/>(Backend-complete R4)"]
    SIGN["Sign lease digitally<br/>typed name / file + hash evidence<br/>not a qualified e-signature<br/>(Backend-complete R6)"]
    PAY["Payments: advance,<br/>monthly rent, method + proof<br/>(Backend-complete R7;<br/>gateway: not chosen)"]
    MAINT["Report + track maintenance<br/>(Backend-complete R8)"]
    MSG["Mediated chat with staff<br/>no direct owner-client thread<br/>BR-84<br/>(Chat platform implemented,<br/>off by default)"]

    REG --> PROF --> SEARCH --> INQ --> MATCH --> VIEW --> APP --> SIGN --> PAY
    PAY --> MAINT
    SIGN -.-> MSG
    MAINT -.-> MSG
```

### 7.11 Diagram 5 — Staff and verification workflows (four-eyes everywhere)

```mermaid
flowchart TB
    IN["Intake funnel"]
    IN --> REGQ["Property registrations<br/>(draft/submitted)<br/>+ BR-14 phone gate"]
    IN --> INQQ["Client inquiries<br/>portal + walk-in<br/>(R4)"]
    IN --> APPQ["Rental applications<br/>BR-33 caps<br/>(R4)"]

    REGQ --> STAFF{"Staff / Property Specialist<br/>verification queue<br/>branch-scoped via BranchAccess"}
    INQQ --> STAFF
    APPQ --> STAFF

    STAFF -->|"approve (atomic)"| PRPL["Property + unit A-1 +<br/>100% ownership created"]
    STAFF -->|"reject / changes_requested"| BACK["Back to owner<br/>reason recorded"]
    STAFF --> MATCH["Run matchmaker<br/>preferences only (BR-15)<br/>match_runs + property_matches"]
    STAFF --> VIEW["Schedule viewing<br/>BR-41/BR-42 escort window<br/>complete + record feedback<br/>BR-44 categories + sentiment"]
    STAFF --> LEASE["Draft lease FR-1:<br/>executing staff id,<br/>dates, fixed duration"]
    LEASE --> DOC["ContractGenerator:<br/>versioned document,<br/>SHA-256 hash"]
    DOC --> MGR{"Manager approval<br/>BR-52 four-eyes<br/>no self-approval"}
    MGR --> SIGN["Dual signatures<br/>owner + client<br/>BR-55 version bump voids<br/>BR-56 fully_signed_at"]
    SIGN --> ACT["Activation transaction:<br/>lease active, listing rented,<br/>deposit row, schedules BR-70"]
    ACT --> FIN["Finance daily ops:<br/>record payment BR-76,<br/>allocations BR-72/73,<br/>fees from agreement U5"]
    FIN --> PMGR{"Manager approves payout<br/>BR-77 four-eyes"}
    PMGR --> PAID["Payout paid +<br/>anonymised statement"]
    STAFF --> MAINT["Maintenance triage/assign/resolve<br/>BR-82 visibility flags"]
    MAINT --> CMGR{"Cost approval<br/>four-eyes (UD-06)"}

    style MGR fill:#f9f,stroke:#333
    style PMGR fill:#f9f,stroke:#333
    style CMGR fill:#f9f,stroke:#333
```

---

## 8. Frontend architecture

### 8.1 Diagram 7 — Frontend architecture

```mermaid
flowchart TB
    BLADE["resources/views/app.blade.php<br/>Inertia root + theme pre-hydration<br/>(localStorage starter_kit_settings)"]
    APP["app.ts — createInertiaApp<br/>import.meta.glob page chunks<br/>Pinia + vue-i18n + PrimeVue Aura<br/>Toast + Confirm services"]
    BOOT["bootstrap.ts — axios +<br/>Laravel Echo (Reverb, pusher-js)"]

    subgraph L["Layouts"]
        CL["CommandLayout (primary)<br/>52px Rail + Topbar + CommandPalette<br/>TweaksPanel + ToastStack<br/>useLivePageFallback"]
        AL["AuthLayout (login/register/2FA)"]
        LEG["AppLayout (legacy navbar,<br/>kept but unused)"]
    end

    subgraph P["62 Pages"]
        AUTH["Auth x8: Login, Register,<br/>ForgotPassword, ResetPassword,<br/>ConfirmPassword, TwoFactorChallenge,<br/>VerifyEmail, RegistrationClosed"]
        WSHP["Workspace x5: Dashboard, Members,<br/>ModuleSettings, Picker, Create"]
        FILES["Files x4: private + company,<br/>trash x2"]
        BRC["Branches x2 · Profiles x4<br/>(Owners/Clients index+show)"]
        PROP["Properties x4:<br/>Index, Show, Registrations<br/>Index+Show (verification queue)"]
        EQP["Equipment + Categories x6<br/>(reference FileOwner module)"]
        PERS["Personal x5: Home, Profile,<br/>UserProfile, ApiTokens,<br/>Notification settings"]
        CHATP["Chat x1 (Echo realtime,<br/>attachments, typing)"]
        ADMIN["Admin x17: Overview, Users x4,<br/>Workspaces x3, Roles x2,<br/>Permissions, AppSettings, Modules,<br/>Mail, Storage, Backups, System,<br/>Monitoring"]
        MISC["Welcome, Legal, Maintenance,<br/>Errors/Error, Share x2,<br/>Notifications x1"]
    end

    subgraph C["Shared layer"]
        COMP["Command components: DataTable,<br/>Dialog, Field, LazyChart (ApexCharts),<br/>Rail, Topbar, WorkspaceSwitcher...<br/>Files components: FileBrowser,<br/>UploadDialog, EntityFiles..."]
        COMP2["20 composables: useLiveList,<br/>useLiveReload, useUserChannel,<br/>useChat, useSidebarItems,<br/>useWorkspace, useUnreadCounts..."]
        STORE["stores/notifications.ts (Pinia)<br/>types/index.d.ts (PageProps)"]
    end

    NAV["useSidebarItems.ts — single nav source<br/>gated by: user.roles / user.permissions /<br/>is_super_admin / workspace.is_admin /<br/>modules registry flags / chat.enabled"]

    BLADE --> APP
    APP --> L
    BOOT --> APP
    L --> P
    P --> C
    C --> NAV
    CL --> NAV
```

### 8.2 Key frontend facts

- **Shared props** (`app/Http/Middleware/HandleInertiaRequests.php`): `auth.user` (with `roles[]`, `permissions[]`, `is_super_admin`, unread counts, `is_impersonating`), `flash`, `mfa_required`, `app_settings`, `modules` (per-module `{enabled, files, log}` resolved by `ModuleRegistry::featuresFor(tenant)`), `workspace`, `current_workspace` (`is_admin`, `can_view_company_files`), deferred `available_workspaces` (`Inertia::defer`).
- **Navigation is triple-gated**: server-side (route middleware + policy) → shared-prop flags → client-side `hideWhen` predicates in `useSidebarItems.ts` and `CommandPalette.vue`. Nothing nav-visible bypasses the server gates.
- **Realtime UI**: private user channel (`App.Models.User.{id}`) → notification badges + Pinia feed; `workspace.{id}.resources` / `admin.resources` → `useLiveList` (surgical row fetch via `utils/fetchJson.ts`) or debounced `useLiveReload`; layout-level `useLivePageFallback` safety net; chat per-conversation channels with typing indicators. All degrade gracefully when Reverb is absent.
- **No listings/acquisition/lease/finance/maintenance pages exist yet** — consistent with the backend HTTP state (§13).
- SSR and PWA are opt-in (`INERTIA_SSR_ENABLED`, `VITE_PWA_ENABLED`); heavy libs (ApexCharts, Leaflet, markdown-it) are dynamic-import isolated.

---

## 9. Realtime, notifications and FR-2

| Concern | Design | Status |
|---|---|---|
| Broadcast transport | Laravel Reverb (Pusher protocol); 6 authorized private channels in `routes/channels.php` (own user, conversation membership, workspace files pings, `admin.*` super-admin only) | **Implemented** (connection default `null` until env set) |
| Change pings | `Support\Events\ResourceChanged` — tiny payload (resource, action, id); clients partial-reload; emitted explicitly via `BroadcastsResourceChanges`, never via observers | **Implemented** |
| Email | `DeliveryLoggedMailChannel` wraps every send; MJML templates compiled from `config/mail-templates.php` registry; per-workspace SMTP via `MailSettingsServiceProvider`; delivery telemetry to `notification_delivery_logs` (**BR-85**) | **Implemented** |
| In-app | Laravel `notifications` table + unread partial index; digests (`notifications:digest` daily 08:00 / weekly Mon 08:00) | **Implemented** |
| Domain notifications | `PaymentRecordedNotification`, `MaintenanceSubmittedNotification`, `LeaseRenewalReminderNotification` (BR-85 windows 60/30 days) + platform notifications (verification, invitation, ban, storage limit…) | **Implemented** (mail path) |
| **FR-2 SMS** | `App\Domains\Notifications\Contracts\SmsGateway` contract + `DeliveryLogger::sendSms` seam wired and logging identically to mail; **no provider bound → nothing attempted** | **Blocked — UD-11** |
| Payment gateway / e-signature providers | No provider chosen; nothing implemented | **Proposed** |

---

## 10. End-to-end system workflow (intended chain vs current boundary)

### 10.1 Diagram 8 — End-to-end workflow

```mermaid
sequenceDiagram
    autonumber
    participant OW as Owner
    participant ST as Staff/Specialist
    participant BM as Branch Manager
    participant CL as Client
    participant SYS as System (services + scheduler)
    participant LE as Ledger (payments/payouts)

    OW->>ST: Submit property registration (BR-14 phone gate)
    ST->>ST: Review; BranchResolver picks branch (BR-20)
    ST->>OW: Approve -> property + unit + ownership (atomic)
    BM->>SYS: Create listing per unit; approve + publish (ST-02)
    CL->>SYS: Register, set preferences (BR-15 criteria)
    SYS->>CL: Matches (rent band + bedrooms + island)
    CL->>ST: Inquiry / viewing request / application (BR-33)
    ST->>CL: Schedule + escort viewing (BR-41/42); record feedback (BR-44)
    ST->>BM: Application approval -> listing reserved
    ST->>BM: Draft lease FR-1 (staff id, date, duration)
    BM->>BM: Four-eyes approval (BR-52)
    SYS->>OW: Signature request; SYS->>CL: Signature request
    OW->>SYS: Sign (hash-bound); CL->>SYS: Sign (hash-bound)
    SYS->>SYS: Activation transaction: lease active,<br/>listing rented, deposit, schedules (BR-70)
    CL->>LE: Pay (method + proof); LE->>SYS: Allocation settles schedule (BR-72/73)
    SYS->>SYS: Monthly fee from agreement (U5); payout calculated
    BM->>LE: Approve payout (BR-77); statement anonymised
    CL->>ST: Maintenance request; ST->>ST: ST-07 triage -> resolve
    SYS->>OW: FR-2 email alerts (payment, renewal 60/30d, maintenance)
    SYS-->>SYS: FR-2 SMS: SmsGateway unbound (UD-11 Blocked)
    Note over OW,CL: Owner sees anonymised insights only<br/>(UD-17 min cohort = 3)
```

### 10.2 What is on either side of the boundary today

**Runs end-to-end on `dev` today (HTTP + UI):** authentication/MFA, workspace lifecycle, RBAC, branch + service-area management, owner/client profile verification incl. audited sensitive reveal, property registration → verification → approval (with live verification queue pages), property/unit/ownership/agreement management, files, equipment, chat (when enabled), notifications, platform administration.

**Backend-complete but unreachable via UI:** inquiries, matchmaker, applications, viewings + feedback, owner insights, leases + contracts + signatures, payments/allocations/deposits/fees/payouts, maintenance. These run in seeders (`LeaseDemoSeeder`, `FinanceDemoSeeder`, `MaintenanceDemoSeeder` exercise the real services) and 1,418 tests including the integrated walkthrough (`tests/Feature/Integration/IntegratedWalkthroughTest`).

---

## 11. Security and data protection

- **Identity data**: AES-256-GCM with dedicated `IDENTITY_ENCRYPTION_KEY` (deviation R1-D1: APP_KEY-derived only outside production) + HMAC-SHA256 blind index; anti-duplicate BR-16; reveal audited.
- **Authorization chain**: `Gate::before` super-admin bypass → workspace-scoped policies (20 registered in `AppServiceProvider`) → `BranchAccess` deny-by-default on staff paths → `BelongsToWorkspace` global scope as final backstop. Super admin is a column (`users.is_super_admin`, deliberately not fillable).
- **Financial integrity**: append-only ledger models throw on update/delete; single-writer services; row-lock settlement; external-reference dedup; four-eyes approvals (lease BR-52, payout BR-77, maintenance cost UD-06, listing publish).
- **Account protection**: Fortify 2FA (confirm + confirmPassword), `EnsureUserIsNotBanned` (ban = logout + session invalidation), session via Redis, Sanctum token management UI, impersonation restricted to super admins with leave flow.
- **HTTP hardening**: `SecurityHeaders` (CSP toggle via `config/security.php`, HSTS when secure) and `RequestId` correlation prepended globally (even 404s carry them); Sentry reporting; Inertia error pages for 403/404/500/503.
- **Files**: private disk, quota enforcement middleware (`storage.available`, `company.storage.available`), password-protected expiring share links, 30-day trash retention purge, exiftool metadata extraction.
- **Privacy by design**: owner statements anonymised (`OwnerStatementPayload`), owner insights aggregated with minimum cohort (UD-17, default 3), mediated chat prevents owner↔client discovery (BR-84), BR-15 excludes sex/DOB from matching, Scout search excludes email PII.

---

## 12. Operations, scheduling and reliability

Scheduled tasks (`routes/console.php` — 11 entries):

| Schedule | Command |
|---|---|
| Daily 01:30 / 02:00 / 06:00 | `backup:clean` / `backup:run` / `backup:monitor` (Spatie Backup) |
| Daily | `activitylog:clean`, `app:snapshot-storage-usage` (03:15), `app:purge-trashed-file-items` (03:45) |
| Daily 08:00 / weekly Mon 08:00 | `notifications:digest` (daily / weekly) |
| Daily 02:10 | `finance:generate-schedules` (rolling top-up, `--dry-run`) |
| Monthly (1st, 05:00) | `finance:calculate-payouts` (`--period`, `--dry-run`) |
| Daily 07:30 | `leases:send-renewal-reminders` (BR-85 windows, `--dry-run`) |

Health: `/up` performs a real dependency probe (DB + Redis ping via `DiagnosingHealth`); `/admin/health` runs queue/broadcast probes through `PingJob`/`PingEvent`; Pulse metrics; Log Viewer and activity log behind admin gates; `starter:doctor` boot validation. Backups, storage snapshots and quotas round out the reliability posture. The docker-compose stack fixes the historic restart-loop/migration-ordering defect recorded in `docs/updates/docker-restart-loop-migration-fix-plan.md` (PG 42830 anchor ordering; `set -e` + `restart: unless-stopped`).

---

## 13. Implementation status master register

| # | Capability | Status | Evidence |
|---|---|---|---|
| 1 | Auth (Fortify, 2FA policy, Socialite, ban) | Implemented | `Auth/*`, `EnsureTwoFactorConfirmed`, `EnsureUserIsNotBanned` |
| 2 | Workspaces + team RBAC + invitations | Implemented | `Workspaces/*`, `config/permission.php` (teams) |
| 3 | Branches + service areas + staff assignment | Implemented | `Branches/*`, `BranchSeeder` |
| 4 | Branch-level staff authorization (UD-01) | **Implemented (H2-1)**, wired into Property/Listings/Acquisition policies; Viewings/Leases/Finance/Maintenance policies pending wiring | `BranchAccess.php`, `6bfd6ec` |
| 5 | Geography (atolls/islands/local areas) | Implemented | `GeographySeeder` |
| 6 | Profiles + encrypted identity registry + preferences | Implemented | `Profiles/*`, `IdentityVault` |
| 7 | Property registration → approval (ST-01) | Implemented (routes + pages) | `PropertyRegistrationController`, `Properties/Registrations/*` |
| 8 | Properties/units/ownership/agreements/media | Implemented (routes + pages) | `Property/*` |
| 9 | Listings (ST-02 backend) | Implemented (backend) | `Listings/*` |
| 10 | Listings HTTP surface (H3-1) | **HTTP-complete (no UI)** | `e2ad98f`, `ListingController`, `ClientListingController`; no `Pages/Listings` |
| 11 | Inquiries / matchmaker / applications (R4) | **Backend-complete** | no `Acquisition/Http`, no routes |
| 12 | Viewings + feedback + owner insights (R5) | **Backend-complete** | no `Viewings/Http` |
| 13 | Leases + contracts + dual signatures (R6, FR-1) | **Backend-complete** | no `Leases/Http`; `LeaseDemoSeeder` exercises pipeline |
| 14 | Payments / allocations / deposits / fees / payouts (R7) | **Backend-complete** | no `Finance/Http`; scheduled commands live |
| 15 | Maintenance (R8) | **Backend-complete** | no `Maintenance/Http` |
| 16 | Mediated chat (BR-84) | Implemented (platform chat; business-context extension present) | `MediatedConversationService`, `conversations.kind` |
| 17 | FR-2 email alerts + delivery logs | Implemented | `DeliveryLoggedMailChannel`, `notification_delivery_logs` |
| 18 | FR-2 SMS alerts | **Blocked (UD-11)** | `SmsGateway` contract unbound |
| 19 | Role dashboards `/owner /client /staff /manager /receptionist` | **Planned** | only `/dashboard`, `/home`, `/admin/*` exist (`01-architecture-audit.md` C3) |
| 20 | Owner availability toggle | **Proposed** (writer roles are R4/R6 services) | `05-cross-domain-workflows.md` §4 |
| 21 | Payment gateway, qualified e-signature | **Proposed** — provider not chosen | `DECISIONS.md` |
| 22 | Public client marketplace | **Descoped (D-4)** — discovery rides R3 search-visibility rules | `DECISIONS.md` §3 |
| 23 | Support tickets / disputes, role upgrade, import/export, sentiment analysis, contractors, owner cost-approval | **Descoped (U14, pending UD-19)** | `DECISIONS.md` §3 |
| 24 | Assignment evidence E (Scrum logs), most of F (screenshots), prototype approval | **Missing / open (UD-19)** | `assignment-evidence-status.md` |
| 25 | Platform admin (users, roles, modules, mail, storage, backups, monitoring, impersonation) | Implemented | `/admin/*`, 17 pages |
| 26 | Files (personal/company/entity, shares, quotas, previews) | Implemented | `Files/*` |
| 27 | Equipment module | Implemented (reference `FileOwner` module; disable decision UD-18 open) | `Equipment/*` |

---

## 14. Diagram index

| # | Diagram | Section |
|---|---|---|
| 1 | Overall system architecture | §3.2 |
| 2 | Database and multi-tenancy architecture | §6.2 |
| 3 | Property lifecycle (registration → asset → listing) | §7.4 |
| 4 | Client journey | §7.10 |
| 5 | Staff and verification workflows | §7.11 |
| 6 | Backend request lifecycle | §5.2 |
| 7 | Frontend architecture | §8.1 |
| 8 | End-to-end system workflow | §10.1 |

---

## 15. Intended-but-not-yet-implemented and descoped roadmap

**Designed and planned (next implementation steps):**
1. W-series continuation — remaining **backend HTTP surfaces** for Acquisition, Viewings, Leases, Finance, Maintenance (only the Listings H3-1 slice has landed; `CHANGELOG.md` "W3 backend HTTP surfaces" currently overstates `dev` — §16, I-1).
2. Remaining `BranchAccess` wiring into Viewings/Leases/Finance/Maintenance policies (BR-77 ledger scopes already reference branch scoping via `User::branches()`).
3. Role-specific portals `/owner`, `/client`, `/staff`, `/manager`, `/receptionist` per `docs/role_requirements/*.md`, including listings search UI, owner earnings dashboard, staff task hub.
4. Module registration for `acquisition`, `leases`, `finance`, `maintenance` (tables/permissions exist; `modules` registry currently seeds only `equipment`, `equipment_category`, `branch`, `owner_profile`, `client_profile`, `properties`, `listings`).
5. FR-2 SMS — blocked until a provider is bound to `SmsGateway` (UD-11).

**Assignment intent deliberately descoped** (`DECISIONS.md` §3, pending prototype approval UD-19): support tickets/disputes, import/export, client→owner role upgrade, public marketplace (D-4), branch phone/email columns (U9), sentiment analysis, contractors, owner cost-approval. Amenities were rejected at design time (`SCHEMA-RECONCILIATION.md` §4.C — NR).

**Open decisions that gate features** (`docs/decisions/DECISIONS.md` — the authoritative register): UD-11 (SMS, Blocked), UD-18 (equipment demo disable), UD-19 (prototype approval), U1 (client sex collection), U3 (MFA scope), U8 (Editor role's `manage branches`), U9 (branch contact columns), U2/U6/U10–U13/U16/U21/U22.

---

## 16. Architecture consistency verification

Ten checks were executed against `dev @ 3149ca8`. Each states its verdict and the **strongest evidence source**; conflicts are recorded, never silently resolved.

| # | Check | Verdict | Strongest evidence |
|---|---|---|---|
| V1 | Role model consistent across seeder, config, AGENTS.md, docs? | **Conflict recorded (I-4)** | `RoleAndPermissionSeeder.php` seeds `Staff`, not "Property Specialist"; AGENTS.md wording differs. Code wins per the corpus's own authority order. |
| V2 | State machines: docs vs enums in code? | **Consistent** (supplement S3's proposed variants differ by design and are self-labelled Proposed) | `App\Domains\*\Enums\*` match `FINAL-INTEGRATED-SCHEMA.md` §11 (leases: `draft|awaiting_signatures|partially_signed|active|expiring|expired|terminated|cancelled`; applications incl. `additional_information_required`; viewings incl. `no_show|rescheduled`) |
| V3 | Database: migration truth vs `FINAL-INTEGRATED-SCHEMA.md`? | **Consistent** with one recorded nuance (I-12) | 124 migrations; live-PG catalogue of 95 tables / 8 partial uniques / 18 CHECKs in `docs/updates/2026-12-19-g0-postgresql-remediation.md` matches migration sources; `view client sensitive data` listed in schema doc §8 is **not seeded** |
| V4 | HTTP surface claims vs routes/controllers? | **Conflict recorded (I-1)** | `CHANGELOG.md` "W3 backend HTTP surfaces" vs only Listings controllers (H3-1) present; Acquisition/Viewings/Leases/Finance/Maintenance have no `Http` dirs and no routes in `routes/workspace.php` |
| V5 | Implementation-status claims across docs vs tree? | **Conflict recorded (I-2, I-3)** | The 2026-12-16 architecture package ("R4–R8 no code exists", listings "Missing") predates R4–R9 delivery; `docs/phases/*/PHASE-LOG.md` citations now dangle (logs deleted in `3149ca8`); `DECISIONS.md` (2026-12-19) is authoritative |
| V6 | UD-01 status consistency? | **Resolved correctly in newer docs; conflict recorded (I-6)** | Older docs say open/deferred; `DECISIONS.md` APPROVED 2026-12-19 + shipped `BranchAccess` (`6bfd6ec`) |
| V7 | Permission inventory: schema doc vs seeder? | **Consistent** for the 42 seeded names; `view client sensitive data` is design-only (I-12) | `RoleAndPermissionSeeder.php` vs `FINAL-INTEGRATED-SCHEMA.md` §8 |
| V8 | Assignment intents vs implemented/descoped? | **Traced; conflicts recorded (I-7, I-8, I-9, I-10)** | Payment status labels, owner toggle, direct owner–tenant messaging, amenities, tickets, role upgrade — each mapped to an implemented mechanism or an explicit descope |
| V9 | MFA scope consistency? | **Conflict recorded (I-5)** | `authentication-spec.md` "all staff roles" vs implemented super-admin + `Admin`/`Branch Manager` gate (`EnsureTwoFactorConfirmed`); open decision U3 |
| V10 | Cross-doc navigation integrity? | **Defects recorded (I-3, I-11)** | `README.md` links to deleted `docs/frontend-architecture.md` (deleted in `2ec0dbd`); README still carries kit-era role wording; `docs/phases/` references dangle |

### Inconsistency register (facts kept, not resolved)

- **I-1 — CHANGELOG W3 claim vs tree.** `CHANGELOG.md` (Added: "W3 backend HTTP surfaces") vs `git log` showing only `e2ad98f H3-1: Listings staff and client HTTP surface`; five R4–R8 domains lack `app/Domains/*/Http`. Strongest source: the tree + git history.
- **I-2 — Stale implementation narrative.** `docs/architecture/01..07`, `assignment-report-b/c/d` (2026-12-16) state R4–R8 "no code exists", listings UI "Missing", UD-01 open. Current tree ships R4–R8 backend, `BranchAccess`, and listings HTTP. Strongest source: the tree; the docs' own inline hedges acknowledge this.
- **I-3 — Dangling references.** `01-architecture-audit.md` and S4 cite `docs/phases/*/PHASE-LOG.md`; the directory was deleted in `3149ca8`. `README.md` links `docs/frontend-architecture.md` (deleted in `2ec0dbd`). Strongest source: the tree.
- **I-4 — Role naming.** AGENTS.md says the seeder seeds "Property Specialist"; the seeder seeds `Staff` (assignment name "Staff / Property Specialist"). Strongest source: `RoleAndPermissionSeeder.php`.
- **I-5 — MFA scope.** Spec: mandatory for all staff. Implementation: super admin + `Admin`/`Branch Manager`, and only when `require_2fa_for_admins` is enabled. Open decision U3. Strongest source: `EnsureTwoFactorConfirmed.php`.
- **I-6 — UD-01 lifecycle.** Open (older docs) vs APPROVED + delivered (DECISIONS.md + `BranchAccess`). Strongest source: `DECISIONS.md` (declared authoritative over all other registers).
- **I-7 — Client payment status labels.** `client-user-stories.md` wants pending/paid/partially paid/overdue/failed/refunded on payments; design+code: payments carry **no status column** (immutable ledger, `kind payment|reversal|refund`); paid/overdue is derived on `rent_schedules`. Strongest source: `payments` migration + `FINAL-INTEGRATED-SCHEMA.md` §11.
- **I-8 — Owner availability toggle.** Owner spec wants a direct Available/Rented/Under-Maintenance toggle; design assigns availability writers to application approval (`reserved`) and lease activation (`rented`); no owner endpoint exists. Strongest source: absence in `routes/workspace.php` + `05-cross-domain-workflows.md` §4.
- **I-9 — Direct owner–client messaging.** Owner/client specs mention messaging "to staff or tenants/owners"; design (BR-84) and `MediatedConversationService` implement **mediated threads only**, participants always include ≥1 staff member. Strongest source: `MediatedConversationService.php`.
- **I-10 — Amenities.** Owner spec mentions amenities; reconciliation marks amenity tables NR (not required); no amenity table exists. Strongest source: `SCHEMA-RECONCILIATION.md` §4.C.
- **I-11 — README drift.** README retains kit-era wording ("Admin / Editor / User" roles; starter-kit framing) while AGENTS.md carries the housing role model. Strongest source: the tree.
- **I-12 — `view client sensitive data`.** Listed in `FINAL-INTEGRATED-SCHEMA.md` §8 but not present in the seeder (only `view owner sensitive data`); client sensitive-data reveal is handled through `manage client profiles` + `IdentityVault` paths in code. Strongest source: `RoleAndPermissionSeeder.php`.
- **I-13 — Branch derivation wording.** Assignment: "matches it to the nearest operational branch based on the district input". Implementation: coverage-table lookup over `branch_service_areas` by island, refusing to guess on ambiguity (BR-20). Functionally equivalent, mechanically different. Strongest source: `BranchResolver.php`.

---

## 17. Key source references

**Assignment & intent:** `docs/assignment/Assignment_Descriptions.docx` · `docs/architecture/assignment-analysis.md` · `docs/architecture/assignment-report-a…d-*.md` · `docs/architecture/assignment-evidence-status.md` · `docs/role_requirements/*.md`

**Design corpus:** `docs/database_schema/FINAL-INTEGRATED-SCHEMA.md` · `docs/database_schema/SCHEMA-RECONCILIATION.md` · `docs/architecture/01…07-*.md` · `docs/architecture/supplements/*` · `docs/decisions/DECISIONS.md` (authoritative register) · `docs/architecture/first_init_docs/*` (kit-era, demoted)

**Execution evidence:** `docs/updates/2026-12-19-*.md` · `CHANGELOG.md` · `AGENTS.md` · `README.md`

**Code (implementation truth):**
- Tenancy & access: `app/Domains/Workspaces/{Models/Workspace.php,Support/{WorkspaceContext.php,WorkspaceMembership.php}}`, `app/Http/Middleware/{ResolveWorkspace.php,EnsureWorkspaceAdmin.php,EnsureSuperAdmin.php}`, `app/Domains/Branches/Services/BranchAccess.php`, `config/permission.php`
- Lifecycles: `app/Domains/{Property,Listings,Acquisition,Viewings,Leases,Maintenance,Profiles}/Services/*.php`, `app/Domains/Finance/Services/{PaymentRecorder,AllocationService,ScheduleGenerator,DepositService,FeeCalculator,PayoutCalculator,OwnerStatementPayload}.php`
- Contracts & signatures: `app/Domains/Leases/Services/{ContractGenerator,SignatureService}.php`
- Identity & privacy: `app/Domains/Profiles/Services/{IdentityVault,ProfileLifecycle}.php`, `app/Domains/Viewings/Services/OwnerInsightsQuery.php`, `app/Domains/Chat/Services/MediatedConversationService.php`
- Notifications: `app/Domains/Notifications/{Services/DeliveryLogger.php,Contracts/SmsGateway.php,Channels/DeliveryLoggedMailChannel.php}`
- Routing: `routes/web.php`, `routes/workspace.php`, `routes/channels.php`, `routes/console.php`, `bootstrap/app.php`
- Schema: `database/migrations/*` (124), `database/seeders/*` (21), integrity suites `tests/Feature/Integrity/*`
- Frontend: `resources/js/app.ts`, `resources/js/Layouts/CommandLayout.vue`, `resources/js/composables/useSidebarItems.ts`, `app/Http/Middleware/HandleInertiaRequests.php`, `resources/js/Pages/**` (62 pages)
