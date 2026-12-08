# Target Architecture

Status of everything below: `[TARGET]` unless marked. Diagram IDs match `diagrams/catalogue.md`.

## 1. Architectural principles

1. **Extend, don't replace.** New code lives in `app/Domains/<Domain>` and registers through the module registry, activity log, morph aliases and broadcast trait exactly like `Branch` did.
2. **One company, many branches.** Workspace = tenant boundary (one in production). Branch = organisational boundary *inside* the tenant (ADR-001).
3. **Authorization is layered and deny-by-default** (R-04): middleware → account-type gate → permission → policy → query scope → DB constraint.
4. **Lifecycle is data.** Every long-lived entity has a status column, a state diagram and allowed transitions enforced in one service class.
5. **History is preserved.** Money, signatures and decisions are append-only or versioned.
6. **Reuse before create.** Files, chat, notifications, activity log, module registry and settings already exist.

## 2. SYS-01 System context

**Purpose:** who and what interacts with the system. **Status:** target context; Email provider exists in the kit, SMS provider is unresolved (UD-09 area, ADR-013).

```mermaid
flowchart LR
    Owner([Property Owner])
    Client([Client / Tenant])
    Spec([Property Specialist])
    Recep([Receptionist])
    Mgr([Branch Manager])
    Admin([System Administrator])

    System["HOUSING_4_RAAJJE<br/>property management web application"]

    Mail[[Email provider]]
    Sms[[SMS gateway - provider TBD]]
    Files[(File storage)]
    Db[(Relational database)]

    Owner -->|register property, view dashboard, sign lease| System
    Client -->|search, apply, sign lease, pay tracking, maintenance| System
    Spec -->|verify, match, view, lease, payments| System
    Recep -->|inquiries, schedule viewings| System
    Mgr -->|approve leases, reports| System
    Admin -->|provision staff, configure, audit, backup| System

    System --> Mail
    System --> Sms
    System --> Files
    System --> Db
```

**Explanation:** Six human actors, two outbound notification channels, two storage systems. Ministries/banks are *not* integrated: payments are recorded manually (ADR-009).
**Assumptions:** no payment gateway; no national-ID registry integration.

## 3. SYS-02 High-level architecture

```mermaid
flowchart TB
    subgraph Client_tier["Browser"]
        Vue["Vue 3 SPA - Inertia pages"]
        Echo["Laravel Echo client"]
    end

    subgraph App_tier["Laravel application"]
        MW["Middleware pipeline<br/>auth - verified - MFA - ResolveWorkspace - profile/role gate - module"]
        Ctl["Controllers"]
        Pol["Policies and permission checks"]
        Svc["Domain services - lifecycle rules"]
        Mod["Eloquent models<br/>BelongsToWorkspace + branch scopes"]
        Evt["Events, notifications, jobs"]
    end

    subgraph Infra["Infrastructure"]
        Db[(Database)]
        Fs[(File storage)]
        Q["Queue worker"]
        Sch["Scheduler"]
        Rv["Reverb websocket server"]
        Ext[[Email and SMS providers]]
    end

    Vue -->|HTTP + Inertia| MW --> Ctl --> Pol --> Svc --> Mod --> Db
    Svc --> Fs
    Svc --> Evt --> Q --> Ext
    Sch --> Svc
    Evt --> Rv --> Echo
    Echo --- Vue
```

**Explanation:** Controllers stay thin; **domain services** own state transitions (new for this project, as the kit's CRUD is simple). Policies sit before services. The scheduler drives lease reminders, charge generation and payout calculation.
**Decision:** services, not model observers, trigger events (kit convention: broadcasts are controller/service-called).

## 4. SYS-03 Application component (domain modules)

```mermaid
flowchart LR
    subgraph Existing["Existing starter kit"]
        Auth[Auth and Users]
        Access[Access - roles and permissions]
        Ws[Workspaces]
        Files[Files]
        Chat[Chat]
        Notif[Notifications and mail]
        Mods[Module registry]
        Ops[Ops - activity log, backups]
    end

    subgraph P1["Phase 1"]
        Br[Branches]
    end

    subgraph New["Target modules"]
        Dir[Directory - districts, feedback reasons]
        Par[Parties - owner and client profiles]
        Prop[Properties and verification]
        Disc[Discovery and matching]
        App[Applications]
        View[Viewings and feedback]
        Lease[Leases and signatures]
        Fin[Finance - charges, payments, payouts]
        Maint[Maintenance]
        Inq[Inquiries]
        Rep[Reports and dashboards]
        Portal[Portal shell - owner and client routes]
    end
```

**Explanation:** Module names become domain folders. The diagram shows grouping only; dependencies are in SYS-04.

## 5. SYS-04 Module dependency

```mermaid
flowchart TD
    Br[Branches] --> Dir[Directory]
    Dir --> Par[Parties]
    Dir --> Prop[Properties]
    Par --> Prop
    Prop --> Disc[Discovery and matching]
    Prop --> View[Viewings]
    Par --> App[Applications]
    Prop --> App
    App --> View
    App --> Lease[Leases and signatures]
    Lease --> Fin[Finance]
    Lease --> Maint[Maintenance]
    Prop --> Maint
    Fin --> Rep[Reports]
    View --> Rep
    Lease --> Rep
    Maint --> Rep
    Files[(Files)] -.-> Prop
    Files -.-> Lease
    Files -.-> Maint
    Chat[(Chat)] -.-> App
    Chat -.-> Lease
    Notif[(Notifications)] -.-> Lease
    Notif -.-> Fin
    Notif -.-> Maint
```

**Reading it:** solid arrows = hard data dependency (FK or rule); dashed = reuse of an existing kit service. `RentalApplication` may be linked to a viewing, but an approved workflow or viewing schedule must not turn a viewing into the application parent: both point to the exact property and application linkage is optional for a viewing. This drives the phase order in `development/phase-plan.md`.

## 6. SYS-05 Deployment (inferred)

**Status:** **inferred** from docs (Docker `make test-all`, Reverb, queue/scheduler needs, Fedora dev machine). Confirm the production target (university server, VPS?) before submission.

```mermaid
flowchart LR
    U([Browser]) -->|HTTPS| Web["Web server<br/>Nginx or Apache + PHP-FPM"]
    U -->|WSS| Rv["Reverb"]
    Web --> App["Laravel app"]
    App --> Db[(PostgreSQL - to confirm)]
    App --> Fs[(Local or object storage)]
    App --> Q["Queue worker"]
    Sch["Cron - schedule:run"] --> App
    Q --> Mail[[SMTP provider]]
    Q --> Sms[[SMS gateway]]
    Bk["Backup job"] --> Db
    Bk --> Fs
```

## 7. SYS-06 Workspace and branch tenancy architecture

```mermaid
flowchart TD
    W["Workspace: Housing_4_Raajje<br/>tenant boundary - team id for roles"]
    W --> B1["Branch 1 Male"]
    W --> B2["Branch 2 Hulhumale"]
    W --> B3["Branch 3 Villingili"]

    B1 & B2 & B3 -->|branch_user, many to many| S[Staff users]
    B1 & B2 & B3 -->|manager_id, one per branch| M[Managers - subset of staff]
    D[Districts] -->|each maps to one branch| B1
    D --> B2
    D --> B3
    D --> P[Properties - branch derived from district]
    P --> Ch["Branch-owned children<br/>applications, viewings, leases, payments, maintenance<br/>carry branch_id"]
    O[Owners and clients] -.->|profile/relationship; not staff branch membership| B1
```

**Isolation strategy (summary; full in `database/physical-schema.md` §6):**
- *Workspace*: `workspace_id` + `BelongsToWorkspace` `[EXISTING]`.
- *Branch*: **not** a global scope (Admin and cross-branch staff need multi-branch views). Instead each module exposes `visibleTo(User)` query scope backed by one `BranchAccess` service and a policy per model.
- *Ownership*: owners/clients reach only rows tied to their profile id.

## 7a. Backend ↔ frontend interaction

| Concern | Rule |
|---|---|
| Staff app | Existing Inertia pages and layout; new pages under `resources/js/Pages/<Module>/` |
| Portal | New `Portal/` pages + portal layout; separate route file `routes/portal.php` with account-type middleware |
| Data to Vue | Props only; never send fields the role must not see (field-level filtering happens server side) |
| Live updates | `ResourceChanged` via `BroadcastsResourceChanges` for staff lists; private channels authorised by policy |
| Validation | Server is authoritative; Vue `useForm` shows errors; business-rule failures return 422 with plain messages |
| Files | Upload through the kit's file controllers; access derived from owning entity policy |

## 8. Subsystem specifications

Each block: **Purpose · Actors · Depends on · Data owned · Key rules · Authorization · Backend · Frontend · Integration.** Rule IDs → `business-rules.md`. Entity columns → `data-dictionary.md`.

### 8.1 Organisation & branch management `[PHASE-1]` + gaps
- **Purpose:** define branches, staff assignment, managers. **Actors:** Admin, Manager (read/own), staff (read).
- **Depends on:** Workspaces, Users. **Data:** `branches`, `branch_user`.
- **Rules:** BR-01..08. **Authz now:** `manage branches` for Admin/Editor `[PHASE-1]`. **Target:** Admin manages all; Manager edits own branch details and staff list (UD-01); staff read their branches.
- **Backend:** add `BranchAccess` service, `BranchPolicy`, account-type filter on staff pickers, optional `branches.code`. **Frontend:** show "my branches" switcher/filter. **Integration:** every module reads `BranchAccess::branchIdsFor($user)`.

### 8.2 Authentication & account management
- **Purpose:** identity for six actors. **Depends on:** Fortify `[EXISTING]`.
- **Data:** `users`, 2FA columns `[EXISTING]`, target OwnerProfile/ClientProfile records. A global `users.account_type` is not approved: it would be ambiguous across workspaces and is redundant when staff roles, workspace membership and external profiles are separated.
- **Rules:** BR-10..13. **Backend:** separate owner/client registration actions; staff creation by Admin only; `EnsureMfa` middleware for staff; disable generic self-registration for staff. **Frontend:** three entry points (staff login, owner register, client register) with distinct copy; MFA enrolment page.

### 8.3 Staff management
- **Purpose:** provision staff, roles, branch assignment in one flow. **Actors:** Admin (Manager may add existing staff to own branch: UD-01).
- **Data:** `users`, `workspace_user`, role assignments, `branch_user`.
- **Rules:** BR-06, BR-10. **Backend:** `ProvisionStaff` service (create user → workspace membership → role → branches → invitation email). **Frontend:** staff list per branch; create-staff wizard.

### 8.4 Owner & client management (Parties)
- **Data:** `owner_profiles`, `client_profiles`, `client_preferred_districts`.
- **Rules:** BR-14..18. **Authz:** self-edit; staff by branch visibility (BR-18); sensitive fields masked except Specialist/Manager/Admin. **Backend:** profile policies, phone-verification flow (provider TBD), encrypted casts. **Frontend:** portal profile forms; staff directory with masked fields.

### 8.5 Property management & verification
- **Data:** `properties`, `property_reviews`, files via `file_items`.
- **Rules:** BR-20..28. **Authz:** owner CRUD own (draft/changes_requested); reviewer = branch Specialist/Manager. **Backend:** `PropertyLifecycle` service (submit, review, set availability); reference-code generator; branch derivation. **Frontend:** owner registration form (paper form layout), verification queue, property detail with media.

### 8.6 Discovery & matching
- **Data:** read model over `properties`; `property_matches`.
- **Rules:** BR-23, BR-30, BR-31, BR-15, BR-17. **Backend:** `PropertySearch` query object (indexed filters), `MatchmakerService` (runs on approval and on client criteria change via queued job). **Frontend:** filter UI, result cards, staff "suggested clients" panel.

### 8.7 Rental applications
- **Data:** `rental_applications`. **Rules:** BR-32..36. **Authz:** client own; staff by property branch. **Backend:** `ApplicationLifecycle`. **Frontend:** apply dialog, "my applications", staff review queue.

### 8.8 Viewings & feedback
- **Data:** `viewings`, `viewing_feedback`, `viewing_feedback_reasons`, `feedback_reasons`. **Rules:** BR-40..46. **Authz:** receptionist/specialist schedule; escort completes; owner reads aggregates only. **Backend:** `ViewingLifecycle`, `OwnerInsightsQuery` (aggregates, anonymised). **Frontend:** calendar/list, completion form, owner charts.

### 8.9 Leases & contracts
- **Data:** `leases`, `lease_versions`, `lease_signatures`. **Rules:** BR-50..60. **Backend:** `LeaseLifecycle` (draft → approval → signatures → active), immutable `LeaseVersion` snapshots, `LeaseTimeline` (renewals), contract generator (PDF into `file_items` + SHA-256). **Frontend:** lease builder, approval screen, contract preview, ledger shortcut on property.

### 8.10 Digital signatures
- **Data:** `lease_signatures`. **Rules:** BR-55, BR-56, ADR-010. **Backend:** `SignatureService` (verify actor = party, capture hash/IP/UA/consent version, void on version change). **Frontend:** read-and-consent screen, typed or drawn signature, status tracker.

### 8.11 Finance (payments & deposits)
- **Data:** `lease_charges`, `payments`, `owner_payouts`. **Rules:** BR-70..77, UD-03. **Backend:** `ChargeGenerator`, `PaymentRecorder` (append-only, cap to outstanding, receipt numbers), `PayoutCalculator` (monthly), statement PDF. **Frontend:** record-payment dialog, client "my payments", owner earnings + downloadable statement.

### 8.12 Maintenance
- **Data:** `maintenance_requests`, `maintenance_updates`. **Rules:** BR-80..83. **Backend:** `MaintenanceLifecycle`, notification on submit. **Frontend:** client/owner request form with photos, staff triage board, timeline.

### 8.13 Notifications & communication
- **Data:** kit `notifications`, `conversations` (+context columns), `messages`. **Rules:** BR-84, BR-85. **Backend:** notification classes per event with `database`+`mail`(+`sms` when decided), scheduler commands with dedupe columns; mediated-conversation factory. **Frontend:** bell/feed (exists), conversation list scoped by context.

### 8.14 Dashboards & reporting
- **Data:** derived queries; no new tables. **Rules:** BR-87. **Backend:** `ReportQuery` classes per widget registered in `DashboardWidgetRegistry` `[EXISTING]`. **Frontend:** per-role dashboards (§ui-design 3).

### 8.15 Inquiries (receptionist)
- **Data:** `inquiries`. Priority **Could**. **Backend:** simple CRUD + routing. **Frontend:** inbox.

### 8.16 Security & audit (cross-cutting)
- Activity log on every new model (`LogsActivity`, morph aliases); MFA; encrypted casts; policy tests; isolation tests. See `security/authorization.md`.
