# 03 — Role-Specific Modelling

**Purpose:** model each assignment role: its goals, its permissions, the use cases it owns and the real system surfaces it can reach today.
**Notation:** UML use case diagrams (Mermaid) plus permission matrices. Standard UML actor notation is represented by actor nodes.
**Status labels** apply to every use case.

---

## 1. Actor catalogue

| Actor | Assignment role | System representation | Status |
|---|---|---|---|
| System Administrator | Platform-wide administrator | `users.is_super_admin` flag; `/admin/*` routes with `super.admin` middleware | Implemented |
| Workspace Administrator | Not named separately in the assignment; the System Administrator role maps onto workspace `Admin` in the product | Workspace role `Admin` (team-scoped) | Implemented |
| Branch Manager | Runs one branch | Workspace role `Branch Manager` | Implemented (role and permissions); branch-level data restriction is not implemented (UD-01) |
| Property Specialist / Staff | Verification, matchmaking, viewings, leases | Workspace role `Staff` | Implemented (role); only property/profile layers exist today |
| Receptionist / Front Desk | First contact, intake, lookup | Workspace role `Receptionist` | Implemented (role); intake screens for inquiries are planned |
| Property Owner | External owner | Workspace role `Owner` + `owner_profiles` row | Implemented (registration + profile); owner portal pages are planned |
| Client / Tenant | External client | Workspace role `Client` + `client_profiles` row | Implemented (registration + profile); client portal pages are planned |
| Public visitor (Guest) | Not an assignment role | Unauthenticated routes | Implemented for landing, legal pages, share links, invitation acceptance |

**Mapping decision:** the assignment's Role 1 ("Admin / System Administrator — sets up branches, manages user accounts, assigns roles and permissions, configures system-wide settings") maps to both the platform super-admin and the workspace `Admin` role in code. `docs/phases/phase_2/roles-and-profiles.md` records this mapping explicitly.

---

## 2. Role use-case overview (implemented use cases only)

**Question answered:** which implemented use cases can each role perform now?

```mermaid
flowchart LR
    subgraph Actors
        SA([System Administrator])
        BM([Branch Manager])
        ST([Staff])
        RC([Receptionist])
        OW([Owner])
        CL([Client])
    end

    UC1[Authenticate and manage own profile]
    UC2[Register as Owner or Client]
    UC3[Manage branches and service areas]
    UC4[Manage owner and client profiles]
    UC5[Submit property registration]
    UC6[Review and approve registration]
    UC7[Manage properties, units, ownership, agreements]
    UC8[Manage platform users, roles, workspaces]
    UC9[Configure settings, modules, mail, backups]
    UC10[Prepare listing offer backend service only]
    UC11[Publish listing backend service only]

    SA --> UC1
    BM --> UC1
    ST --> UC1
    RC --> UC1
    OW --> UC1
    CL --> UC1
    OW --> UC2
    CL --> UC2
    SA --> UC3
    BM --> UC3
    SA --> UC4
    BM --> UC4
    ST --> UC4
    RC --> UC4
    OW --> UC5
    ST --> UC6
    BM --> UC6
    ST --> UC7
    BM --> UC7
    SA --> UC8
    SA --> UC9
    BM --> UC10
    ST --> UC10
    BM --> UC11
```

Notes:
- UC10 and UC11 exist only as `ListingLifecycle` service methods and tests. There is no route or page (R3-D2), so no actor can invoke them through the UI yet.
- Use cases for inquiries, matching, viewings, leases, finance and maintenance are **Planned** and shown in §5 instead.
- The use case diagram shows primary actors; `Owner` and `Client` can also view and update their own profiles through self-service policies.

---

## 3. Permission matrix (seeded permissions)

Source: `database/seeders/RoleAndPermissionSeeder.php`; policies in `app/Domains/Profiles`, `app/Domains/Property`, `app/Domains/Listings`.

| Permission | Admin | Branch Manager | Staff | Receptionist | Owner | Client | Editor | User |
|---|---|---|---|---|---|---|---|---|
| `view dashboard` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| `manage profile` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| `manage workspace users` / `manage workspace settings` | ✓ | — | — | — | — | — | — | — |
| file permissions (upload/folders/delete/share/company files) | ✓ | ✓ | ✓ | — | — | — | ✓ (subset) | ✓ (subset) |
| `manage branches` | ✓ | ✓ | — | — | — | — | ✓ | — |
| `view owner profiles` | ✓ | ✓ | ✓ | ✓ | self only | — | — | — |
| `manage owner profiles` | ✓ | ✓ | — | — | self (contact fields only) | — | — | — |
| `view owner sensitive data` | ✓ | ✓ | — | — | self | — | — | — |
| `view client profiles` | ✓ | ✓ | ✓ | ✓ | — | self only | — | — |
| `manage client profiles` | ✓ | ✓ | ✓ | ✓ | — | self only | — | — |
| `view properties` | ✓ | ✓ | ✓ | ✓ | own only (ownership) | — | — | — |
| `manage properties` | ✓ | ✓ | ✓ | — | own registration/self-service | — | — | — |
| `verify properties` | ✓ | ✓ | ✓ | — | — | — | — | — |
| `view listings` | ✓ | ✓ | ✓ | ✓ | own only (`ListingPolicy::viewOwn`) | — | — | — |
| `manage listings` | ✓ | ✓ | ✓ | — | — | — | — | — |
| `publish listings` | ✓ | ✓ | — | — | — | — | — | — |

Important limits:
- All row-level visibility is **workspace-scoped**, not branch-scoped. A Branch Manager with `view properties` sees all properties in the workspace (R2-D1, R3-D1). Branch-level restriction is an open decision (UD-01).
- The table shows role templates. Permissions are checked against the active workspace team.
- `Editor` and `User` are generic starter-kit roles; they have no housing-domain permissions except `manage branches` for Editor.

---

## 4. Role-by-role model: current reachable surfaces

### 4.1 System Administrator

**Goal:** operate the platform: accounts, workspaces, roles, configuration, monitoring.
**Implemented surfaces:** `/admin` overview, `/admin/users`, `/admin/workspaces`, `/admin/roles`, `/admin/permissions`, `/admin/settings`, `/admin/modules`, `/admin/mail`, `/admin/storage`, `/admin/backups`, `/admin/system`, `/admin/monitoring` (Horizon, Pulse, log viewer), impersonation. Inside a workspace: all domain pages.
**Status:** Implemented.
**Assignment alignment:** user/role/branch/settings management is implemented at platform level. Business monitoring (leases, payments) is Planned because those domains are not implemented.

### 4.2 Branch Manager

**Goal:** run a branch: its staff, owners, clients and local property work.
**Implemented surfaces:** branches (including staff assignment and service-area coverage), owner profiles (including sensitive data reveal), client profiles, property registrations review/approve/reject/request changes, properties/units/ownership/agreements/media, generic dashboard.
**Not implemented:** branch-level data filtering; branch manager dashboard page; listing UI.
**Status:** Role and permissions Implemented; branch-scoped management Partially implemented (UD-01 open).

### 4.3 Property Specialist / Staff

**Goal:** verify property submissions and handle operational client/property work.
**Implemented surfaces:** owner profiles without sensitive data, client profiles, property registrations review/approve/reject/request changes, properties/units/media, generic dashboard. Listing preparation is backend-only (no UI).
**Not implemented (Planned R4–R8):** matchmaking, viewing scheduling and completion, application review, lease execution, maintenance handling. No `/staff` dashboard exists.
**Status:** Partially implemented relative to the assignment role.

### 4.4 Receptionist / Front Desk

**Goal:** first contact: capture inquiries, schedule appointments/viewings, update basic profiles, route support tickets.
**Implemented surfaces:** view owners (no sensitive data), view and manage client profiles, view properties and listings (backend policy only; no listing page), generic dashboard.
**Not implemented:** inquiry capture (R4), appointment/viewing scheduling (R5), support ticket routing (no domain), `/receptionist` dashboard.
**Status:** Partially implemented relative to the assignment role.

### 4.5 Property Owner

**Goal:** register and manage property, view availability, leases, earnings and viewing feedback, handle maintenance and messages.
**Implemented surfaces:** self-register as Owner (creates workspace membership and empty `owner_profiles` row), manage own profile, submit/edit/withdraw property registrations, view own properties (via ownership) and own listing through policy (no page), generic dashboard, notifications.
**Not implemented (Planned):** owner portal pages (`/owner`), availability toggle, earnings, viewing feedback, lease view/sign, maintenance, mediated messaging, email/SMS alerts.
**Status:** Partially implemented (identity + registration + property submission).

### 4.6 Client / Tenant

**Goal:** search homes, review lease terms, manage viewings, payments, maintenance and messages.
**Implemented surfaces:** self-register as Client (creates workspace membership and empty `client_profiles` row), manage own profile and preferences, generic dashboard, notifications.
**Not implemented (Planned):** `/client` portal, listing search page, applications, viewings, leases, payments, maintenance, mediated messaging.
**Status:** Partially implemented (identity + profile + preferences).

---

## 5. Planned role use cases (R4–R8)

These use cases are named in the assignment and in the role specifications, and are assigned to roadmap phases. They have **no code**.

```mermaid
flowchart LR
    RC([Receptionist])
    ST([Staff])
    BM([Branch Manager])
    OW([Owner])
    CL([Client])

    U1[Capture inquiry and route it]
    U2[Find matching listings for a client]
    U3[Schedule and complete viewing]
    U4[Record standardised viewing feedback]
    U5[Review rental application]
    U6[Prepare lease and collect signatures]
    U7[Activate lease, create deposit and rent schedule]
    U8[Record payment and allocate to rent]
    U9[Calculate fees and owner payout]
    U10[Report and resolve maintenance request]
    U11[Use mediated business chat]
    U12[Receive renewal, rent and maintenance alerts]

    RC --> U1
    ST --> U1
    ST --> U2
    ST --> U3
    ST --> U4
    ST --> U5
    BM --> U5
    ST --> U6
    BM --> U6
    OW --> U6
    CL --> U6
    BM --> U7
    ST --> U8
    BM --> U9
    OW --> U10
    CL --> U10
    ST --> U10
    OW --> U11
    CL --> U11
    ST --> U11
    OW --> U12
    CL --> U12
```

Mapping to roadmap phases:
- R4: U1, U2, U5 (and the listing `reserved` stamp).
- R5: U3, U4.
- R6: U6, U7.
- R7: U8, U9.
- R8: U10, U11, U12.

**Status: Planned.** Details are in Reports D and in `05-cross-domain-workflows.md`.

---

## 6. Role-switching and identity notes

- A user holds one role per workspace through `model_has_roles.team_id = workspace_id`. A user can belong to several workspaces with different roles (`MultiWorkspaceUserTest`).
- A user may hold both an Owner profile and a Client profile in the same workspace (seeded Owner A case). Each profile is separate; permissions come from role assignments.
- Self-registration accepts only `account_type = owner | client`; it never creates a staff role (`CreateNewUser` validation).
- Staff accounts are created by an administrator or workspace admin through `/admin/users` or the members page.
- Mandatory MFA applies to super admins and to holders of `Admin` or `Branch Manager` on any workspace when `require_2fa_for_admins` is enabled. It does not apply to Staff, Receptionist, Owner or Client.
