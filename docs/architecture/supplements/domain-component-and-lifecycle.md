# Supplement S3 — UML Component Diagrams (per domain group) & Planned Lifecycle State Machines

**Status:** New supplement. `04-domain-implementation-traceability.md` already gives the
ten‑layer table per domain (0 diagrams); this file adds the *structural* view those
tables imply. Existing lifecycles (`02-…` §4) are referenced, not redrawn.
**Notation:** UML component diagram rendered with Mermaid `flowchart`: rounded/=component
provided interface, dashed = planned component (design name only, no file exists),
solid = implemented file path cited in the evidence line.

## 1. Component diagram — platform core (Implemented)

```mermaid
flowchart LR
    subgraph PLAT["Platform components (app/Domains/*)"]
        AUTH["Auth<br/>Fortify actions + responses"]
        USERS["Users<br/>User, profiles, tokens"]
        WS["Workspaces<br/>WorkspaceContext, membership,<br/>ResolveWorkspace"]
        ACC["Access<br/>roles/permissions, EnsureSuperAdmin,<br/>EnsureTwoFactorConfirmed"]
        MOD["Modules<br/>registry + module: gating<br/>+ per-workspace features"]
        SET["Settings / Operations<br/>/admin/*, Pulse, backups"]
    end
    AUTH --> USERS
    AUTH --> WS
    WS --> ACC
    ACC --> MOD
    USERS --> WS
    MOD -. "gates every housing module" .-> SET
```

**Evidence:** `app/Domains/{Auth,Users,Workspaces,Access,Modules,Settings,Operations}`
(top‑level dirs verified this session); wiring detail in `04-…` §§2.1–2.2.
**Status:** Implemented. Key dependency to explain orally: *tenancy is resolved before
authorization* — `ResolveWorkspace` sets the team context that Spatie team‑scoped roles
(`team_id = workspace_id`) are then checked against; `module:` gating sits on top of
both. Branch is **not** in this chain (UD‑01, `01-…:68-70`).

## 2. Component diagram — implemented housing domains

```mermaid
flowchart TB
    GEO["Geography<br/>Country/Atoll/Island/LocalArea<br/>(reference models)"]
    BR["Branches<br/>Branch, BranchServiceArea,<br/>staff assignment"]
    PROF["Profiles (R1)<br/>IdentityVault, ProfileLifecycle<br/>owner/client + preferences"]
    PROP["Property (R2)<br/>PropertyLifecycle, BranchResolver,<br/>ReferenceAllocator"]
    LIST["Listings (R3)<br/>ListingLifecycle, ListingPolicy<br/>NO Http/ layer (R3-D2)"]
    FILES["Files (kit)<br/>FileOwner contract, EntityFileController"]
    GEO --> BR
    BR --> PROP
    PROF --> PROP
    PROP --> LIST
    PROF -. "owner-active gate" .-> LIST
    PROP --> FILES
    PROF --> FILES
```

**Evidence:** domain dirs (`Geography` models only; `Branches/Http`; `Profiles/{Models,Services,Http}`;
`Property/{Models,Services,Policies,Http}`; `Listings/{Models,Enums,Services,Policies}` — no `Http`);
routes `routes/workspace.php:218-281` (branches/owners/clients present, listings absent).
**Status:** Geography/Branches/Profiles/Property **Implemented**; Listings **Partially
implemented** (the missing `Http/` component is the diagram's main teaching point —
a domain can be fully lifecycled and still unreachable by any user).

## 3. Component diagram — planned domains (R4–R8, dashed = no code)

```mermaid
flowchart TB
    ACQ["Acquisition (R4)<br/>InquiryLifecycle, MatchmakerService,<br/>ApplicationLifecycle<br/>PLANNED — design names only"]
    VIEW["Viewings (R5)<br/>ViewingLifecycle, OwnerInsightsQuery<br/>PLANNED"]
    LEASE["Leases (R6)<br/>LeaseLifecycle, ContractGenerator,<br/>SignatureService<br/>PLANNED"]
    FIN["Finance (R7)<br/>ScheduleGenerator, PaymentRecorder,<br/>AllocationService, Fee/PayoutCalculator<br/>PLANNED"]
    MAINT["Maintenance (R8)<br/>MaintenanceLifecycle,<br/>MediatedConversationService<br/>PLANNED"]
    NOTIF2["Notifications + DeliveryLogger (FR-2)<br/>generic kit EXISTS; lease/rent/<br/>maintenance triggers PLANNED"]
    LIST2["Listings availability writers<br/>reserved (R4), rented/available (R6)<br/>PLANNED"]
    ACQ --> LIST2
    ACQ --> VIEW
    VIEW --> LEASE
    LEASE --> FIN
    LEASE --> MAINT
    FIN --> NOTIF2
    MAINT --> NOTIF2
    LEASE -. "activates" .-> LIST2
```

**Evidence:** the shipped domain services (`app/Domains/*/Services/` — lifecycle classes implemented across R2–R8);
Report B §4 planned tables. **Status: Planned.** These class names are *approved design
names*, not files — examiners must not be shown this diagram without the dashed/planned
labelling. If R4 code lands with different names, this diagram is updated, not silently
reused.

## 4. Planned lifecycle state machines (R4–R8)

State names are taken from the roadmap and Report B §4; where the roadmap cites a
state‑table ID (ST‑03, ST‑05, ST‑07) without enumerating every state in the text read,
inferred states are marked **(Proposed)** in the notes. All diagrams: **Planned**.

### 4.1 Client inquiry (R4) — `InquiryLifecycle`

```mermaid
stateDiagram-v2
    [*] --> new
    new --> routed : branch + assignee set
    routed --> contacted : staff outreach (Proposed)
    contacted --> converted : inquiry yields application (Proposed)
    new --> closed : duplicate / invalid (Proposed)
    routed --> closed : no suitable stock (Proposed)
    converted --> [*]
    closed --> [*]
```

### 4.2 Rental application (R4) — `ApplicationLifecycle`, ST‑03

```mermaid
stateDiagram-v2
    [*] --> submitted : client active + listing published/available gates
    submitted --> under_review : staff review (Proposed name)
    under_review --> approved : BR-33 open-application cap checked
    under_review --> rejected
    under_review --> withdrawn : client withdraws (Proposed)
    approved --> converted_to_lease : written ONLY by R6 lease service
    rejected --> [*]
    withdrawn --> [*]
    converted_to_lease --> [*]
```

### 4.3 Viewing (R5) — `ViewingLifecycle`

```mermaid
stateDiagram-v2
    [*] --> scheduled : future time + escort (BR-41/42)
    scheduled --> confirmed : (Proposed)
    scheduled --> rescheduled : collision check on new escort/time
    rescheduled --> confirmed : (Proposed)
    confirmed --> completed : staff_user_id + completed_at recorded
    scheduled --> cancelled : reason required
    confirmed --> no_show : (Proposed)
    completed --> [*]
    cancelled --> [*]
    no_show --> [*]
```

### 4.4 Lease (R6) — `LeaseLifecycle`, ST‑05

```mermaid
stateDiagram-v2
    [*] --> draft
    draft --> pending_approval : submit (BR-52)
    pending_approval --> awaiting_signatures : approved_by/at stamped
    pending_approval --> draft : changes requested (Proposed)
    awaiting_signatures --> awaiting_signatures : version bump voids<br/>pending signatures
    awaiting_signatures --> active : both signatures on final version<br/>= activation transaction
    active --> expired : end date reached (Proposed)
    active --> terminated : (Proposed)
    pending_approval --> cancelled : (Proposed)
    active --> renewed : successor via renewed_from_lease_id
    expired --> [*]
    terminated --> [*]
    cancelled --> [*]
    renewed --> [*]
```

Evidenced spine: `draft → pending_approval → awaiting_signatures → active`
(roadmap `:134`). Terminal/branch states beyond that spine are **Proposed** until the
R6 phase doc fixes ST‑05.

### 4.5 Owner payout (R7) and maintenance request (R8) — fully evidenced vocabularies

```mermaid
stateDiagram-v2
    state "Owner payout (R7)" as Payout {
        [*] --> calculated
        calculated --> approved
        approved --> paid
        calculated --> void
        approved --> void
        paid --> [*]
        void --> [*]
    }
    state "Maintenance request (R8, ST-07)" as Maint {
        [*] --> reported
        reported --> triaged : assign (Proposed name)
        triaged --> in_progress : (Proposed name)
        in_progress --> resolved : resolution notes
        in_progress --> in_progress : visibility-flagged updates
        resolved --> closed : (Proposed)
        resolved --> [*]
        closed --> [*]
    }
```

Payout states `calculated|approved|paid|void` are verbatim from Report B §4.4 +
`UNIQUE(lease_id, period_month)`; maintenance `triage/assign/progress/resolve/close`
verbs are from the roadmap (`:162`) — state *names* shown are the minimal reading.

### 4.6 Deliberately no state machine: payments & rent schedules (R7)

`payments` is an **append‑only ledger** (receipt/refund/reversal rows; no update or
delete paths, roadmap `:148`). Modelling payment "states" would invent behaviour the
design forbids. `rent_schedules` paid/overdue is *derived* from allocations, not a
stored lifecycle. This is the correct academic answer to "why is there no diagram here?"

**Limitations:** ST‑03/ST‑05/ST‑07 full enumerations live in the phase specifications;
until R4–R8 phase docs exist, §4.1–4.3 branch states and §4.4 terminals remain Proposed.
