# Authorization and Security Design

Everything here is `[TARGET]` unless tagged. Research basis: R-01…R-05 (Laravel policies, Spatie teams, OWASP authorization and multi-tenant cheat sheets). **Principle: deny by default; every route-bound object passes a policy; the matrix below is turned into automated tests.**

## 1. Actors and account model

No global `users.account_type` field is documented as implemented or approved. Staff accounts are workspace members with team-scoped roles and optional `branch_user` membership. Owner/client accounts are normal authenticated users with OwnerProfile/ClientProfile records and ownership policies. This avoids showing external users in staff lists or allowing a role to transfer across workspaces.

| Role key (Spatie, team = workspace) | Actor | External/profile identity | Branch scope rule |
|---|---|---|---|
| `admin` | System Administrator | staff | All branches |
| `branch_manager` | Branch Manager | staff | Branches where `branches.manager_id = user` (always also in `branch_user`) |
| `property_specialist` | Staff / Property Specialist | staff | Branches in `branch_user` |
| `receptionist` | Receptionist | staff | Branches in `branch_user` |
| `owner` | Property Owner | OwnerProfile | Own properties/leases only |
| `client` | Client / Tenant | ClientProfile | Own applications/leases/payments only |

Existing roles `Admin/Editor/User` `[EXISTING]`: `Admin` becomes System Administrator. `Editor` and `User` are retired or left unassigned (UD-02). Platform flag `is_super_admin` `[EXISTING]` is for the platform operator/developer only, not for company staff (ADR-004).

## 2. Authorization layers (SEC-03 flow)

```mermaid
flowchart TD
    R[Request] --> A{Authenticated and email verified?}
    A -- no --> X1[Redirect to login]
    A -- yes --> M{Staff or admin: MFA completed?}
    M -- no --> X2[Redirect to MFA setup or challenge]
    M -- yes --> W{ResolveWorkspace: member of workspace?}
    W -- no --> X3[403]
    W -- yes --> T{Route group matches staff/owner/client profile and role?}
    T -- no --> X4[403 or redirect to correct area]
    T -- yes --> P{Spatie permission for the action?}
    P -- no --> X5[403 and log]
    P -- yes --> O{Policy: object in my branch set or owned by me?}
    O -- no --> X6[404 for cross-scope ids, 403 otherwise - log]
    O -- yes --> F[Field-level filter for role]
    F --> OK[Response]
```

**Rules:** (1) cross-scope object ids return 404 where revealing existence would leak (the Phase 1 `assertBelongs` precedent); (2) every denial writes an activity-log entry (SR-12); (3) `visibleTo` query scopes are used for lists so denied rows are never loaded.

## 3. Workspace, branch and ownership access rules (SEC-02)

```mermaid
flowchart LR
    subgraph Staff_side["Staff"]
        Adm[Admin] -->|all| BA[BranchAccess service]
        Mg[Branch Manager] -->|manager_id| BA
        Sp[Specialist] -->|branch_user| BA
        Rc[Receptionist] -->|branch_user| BA
    end
    BA -->|branch id set| VS[visibleTo scope and policy]
    VS --> BR[(Branch-owned rows: properties, applications, viewings, leases, payments, maintenance, inquiries)]
    subgraph External["External"]
        Ow[Owner] -->|profile id| OW[Ownership policy]
        Cl[Client] -->|profile id| OW
    end
    OW --> OR[(Own rows only)]
```

| Rule | Statement |
|---|---|
| BAC-01 | `BranchAccess::branchIdsFor(User)`: Admin → all active+archived branches; other staff → union of `branch_user` branches and managed branches; external → empty set |
| BAC-02 | A branch-owned row is readable/writable by staff iff `row.branch_id ∈ branchIdsFor(user)` and the permission allows the action |
| BAC-03 | Owner/client profile visibility to staff (BR-18): own branches **or** related activity in own branches |
| BAC-04 | Owners reach rows via `owner_profile.user_id = auth id` on the property/lease chain; clients via `client_profile.user_id = auth id` |
| BAC-05 | Cross-branch client activity: a client can apply to any branch's property; only the property's branch staff see that application |
| BAC-06 | Branch manager authority = Specialist rights in own branches + lease approval, deposit refund approval, payout approval, termination approval, branch reports, branch staff list edits (UD-01) |
| BAC-07 | Reassigning a property's branch: Admin only |
| BAC-08 | Receptionist: no financial data, no identity numbers, no bank details |

## 4. SEC-01 Role–permission matrix

Legend: **A** all branches · **B** own branch set · **O** own records · **R** read only · **—** no access · **W** write · **Ap** approve.
Permission strings follow the kit's `verb noun` style (e.g. `manage branches`), proposed in the last column. **This matrix is a proposal; items marked ⚑ depend on a UD.**

| Resource / action | Admin | Branch Manager | Specialist | Receptionist | Owner | Client | Permission (proposed) |
|---|---|---|---|---|---|---|---|
| Branches: view | A | B | B | B | — | — | `view branches` |
| Branches: create/edit/archive/delete | A | B (edit own only ⚑UD-01) | — | — | — | — | `manage branches` |
| Branch staff / manager assignment | A | B ⚑ | — | — | — | — | `manage branch staff` |
| Staff accounts: provision, roles | A | — | — | — | — | — | `manage staff` |
| Districts, feedback reasons, settings | A | — | — | — | — | — | `manage master data` |
| Owner profile: view | A | B | B | B (contact only) | O | — | `view owners` |
| Owner profile: edit contact | A | B | B | B | O | — | `edit owner contact` |
| Owner identity/bank fields: view | A | B | B | — | O | — | `view owner sensitive` |
| Client profile: view | A | B | B | B (contact only) | — | O | `view clients` |
| Client profile: edit contact | A | B | B | B | — | O | `edit client contact` |
| Client sex/DOB/ID: view | A | B | B | — | — | O | `view client sensitive` |
| Property: create | A | B | B (on behalf) | B (on behalf) | O | — | `create properties` |
| Property: verify / reject | A | B | B ⚑UD-12 | — | — | — | `verify properties` |
| Property: edit | A | B | B | — | O (draft/changes) | — | `edit properties` |
| Property: set availability | A | B | B (off-platform) | — | O (avail/maint) | — | `set availability` |
| Property: search/list approved | A | B | B | B | O (own) | A (approved+available only) | `search properties` |
| Property: owner dashboard | — | R (B) | R (B) | — | O | — | `view property insights` |
| Matchmaker suggestions | — | B | B | — | — | — | `view matches` |
| Applications: create | — | B | B (on behalf) | B (on behalf) | — | O | `create applications` |
| Applications: review/decide | A | B (Ap) | B (Ap) | — | — | — | `review applications` |
| Applications: withdraw | — | — | — | — | — | O | — (owner of record) |
| Viewings: request | — | B | B | B | — | O | `request viewings` |
| Viewings: schedule/assign | A | B | B | B | — | — | `schedule viewings` |
| Viewings: complete + feedback | A | B | B (escort) | — | — | — | `complete viewings` |
| Viewing feedback raw comment | A | B | B | — | — | — | `view feedback detail` |
| Leases: create/edit draft | A | B | B | — | — | — | `create leases` |
| Leases: approve / early terminate | A | B (Ap) ⚑UD-06 | — | — | — | — | `approve leases` |
| Leases: view | A | B | B | R (status only) | O | O | `view leases` |
| Lease signature: sign | — | — | — | — | O (as lessor) | O (as lessee) | owner-of-record only |
| Charges: view | A | B | B | — | O (anonymised) | O | `view charges` |
| Payments: record / reverse | A | B | B ⚑UD-12 | — | — | — | `record payments` |
| Deposit refund | A | B (Ap) | B (request) | — | — | — | `approve refunds` |
| Owner payouts: calculate/approve | A | B (Ap) | R | — | — | — | `manage payouts` |
| Owner earnings/statements | A | B | B | — | O | — | `view earnings` |
| Maintenance: submit | — | B | B | B | O | O (active lease) | `submit maintenance` |
| Maintenance: triage/assign/update | A | B | B | — | — | — | `manage maintenance` |
| Maintenance: view | A | B | B | R | O | O | `view maintenance` |
| Mediated messaging | A | B | B | R | O (own context) | O (own context) | `use mediated chat` |
| Inquiries | A | B | B | B | — | — | `manage inquiries` |
| Branch reports (occupancy, finance, staff performance) | A | B | R (own stats) | — | — | — | `view reports` |
| Audit log, backups, system settings | A | — | — | — | — | — | `manage system` |

**Why Receptionist has no finance or identity access:** AR-34 asks for separation between front-desk tasks and managerial/financial oversight.
**Per-record narrowing:** "B" always means *only rows whose branch is in my set*. "Escort" means the assigned staff of that viewing.

## 5. Authentication and MFA requirements

| Req | Statement |
|---|---|
| AU-01 | Email verification required for all accounts `[EXISTING]` |
| AU-02 | Fortify two-factor available to everyone `[EXISTING]` |
| AU-03 | Staff roles must complete MFA enrolment before reaching any staff route; a middleware redirects until enrolled (Phase 2) |
| AU-04 | Owners/clients: optional MFA; **re-authentication step before signing a lease** (password or MFA challenge) |
| AU-05 | Banned or suspended accounts denied at login `[EXISTING]` |
| AU-06 | Generic public registration cannot create staff membership or a staff role; staff are provisioned by Admin |
| AU-07 | Session timeout and password policy follow kit defaults; review rate limiting on login and OTP |

## 6. Sensitive data classification (SEC-04 data isolation rules)

| Data | Class | Protection | Visible to |
|---|---|---|---|
| National ID / passport number | High | Encrypted cast + blind-index hash; masked in lists (last 3 chars) | Admin, Manager, Specialist (branch); subject |
| Bank account number | High | Encrypted cast; masked | Admin, Manager, payout approver; subject |
| Client sex, DOB | High; **non-decisional** | Not exposed in lists/reports; never used in matching | Admin, Manager, Specialist (branch); subject |
| Phone, email | Medium | Role-limited | Staff of branch; counterparties only via mediation |
| Client comment (viewing) | Medium | Staff-only column | Staff of branch |
| Payment records | High integrity | Append-only | Staff finance roles; owner anonymised; client own |
| Contract PDFs, signatures | High integrity | Hash, versioned, stored via file system with policy | Parties + branch staff |
| Activity log | Audit | Immutable | Admin |

**Owner view anonymisation (BR-45):** identifiers of clients are never returned in owner payloads; only counts, reason categories, dates, `owner_summary`, lease start/duration/payment status.

## 7. Security requirements catalogue (SR)

| ID | Requirement | Source | Test |
|---|---|---|---|
| SR-01 | Deny by default; unknown ability = deny | R-04 | Policy unit test |
| SR-02 | Validate permissions on every request (HTTP, XHR, broadcast channel auth) | R-04 | Route inventory test: each non-public route has a policy/permission |
| SR-03 | Least privilege per matrix; no role gets a permission without a matrix row | R-04 | Matrix-driven test |
| SR-04 | Role-permission matrix encoded as a data table and asserted by a generated Pest dataset | R-04 | `RolePermissionMatrixTest` |
| SR-05 | Object-level checks on every route-model-bound endpoint | R-05 | Cross-branch / cross-owner 404/403 tests |
| SR-06 | Branch isolation tests: staff A cannot list/read/update branch B rows in each module | R-03 | Per-module isolation test |
| SR-07 | Owners cannot read other owners' properties/earnings; clients cannot read other clients' data | R-05 | IDOR tests |
| SR-08 | Sensitive fields encrypted and masked | R-08 | Unit + resource tests |
| SR-09 | No raw SQL with user input; mass-assignment protected (`$fillable`) | Kit practice | Static analysis |
| SR-10 | Financial rows immutable at app level; DB role without UPDATE/DELETE on `payments` considered later | NFR-D01 | Test + review |
| SR-11 | File access via policy of owning entity; no public storage URLs for documents | Files module | Feature test |
| SR-12 | Log authz denials, logins, role changes, sensitive field reads, state transitions | R-04 | Activity-log assertions |
| SR-13 | Rate limit login, OTP, signature endpoints | Best practice | Throttle test |
| SR-14 | CSRF/session protections kept (Inertia default) | Kit | Existing |
| SR-15 | Signature: identity re-check, hash match, audit trail (IP, UA, time, consent version) | ADR-010 | Service tests |
| SR-16 | Broadcast channels for new resources authorise by policy, never by membership alone | R-03 | Channel auth test |
| SR-17 | Chat: external users cannot start arbitrary conversations; only mediated contexts | Baseline finding 1 | Chat test |
| SR-18 | Staff pickers and member lists include only workspace members with staff roles; external profiles are excluded | Baseline finding 1 | Branch staff + member list tests |
| SR-19 | Backups encrypted at rest and restore tested | NFR-A01 | Runbook |

## 8. Required abuse-case scenarios

| Scenario | Threat/misuse | Expected behaviour | Enforcement layer | Test |
|---|---|---|---|---|
| Malé staff requests a Hulhumalé-only record | Cross-branch read or update | Return 404 where existence would leak, otherwise 403; never return branch B fields | Workspace middleware; BranchAccess; model policy; visibleTo query | `malé_staff_cannot_read_hulhumale_property` and equivalent update test |
| User requests another Workspace property ID | Cross-tenant object access | Workspace scope and route guard deny/404; no row loaded | ResolveWorkspace/BindDefaultWorkspace; BelongsToWorkspace; policy | Cross-workspace Pest dataset |
| Owner requests another Owner's property | Broken object ownership | 404/403; no owner ID, phone or earnings in response | OwnerProfile ownership policy; resource whitelist | Owner IDOR feature test |
| Client requests another Client's application | Cross-client data exposure | 404/403; only own application payload | ClientProfile ownership policy; branch staff policy for staff | Client IDOR feature test |
| User tries to alter a signed lease | Content-integrity and consent bypass | 422/403; immutable version and signatures remain unchanged | LeasePolicy; LeaseLifecycle allowed transitions; DB RESTRICT | Signed-lease mutation test and version snapshot test |
| Staff tries to modify historical payment records | Silent financial alteration | Reject update/delete; provide reversal workflow | PaymentRecorder; append-only app policy; DB privileges/restrict FK | Payment immutability/reversal tests |
| Branch manager manages a branch they do not belong to | Escalated branch authority | Deny regardless of role; branch list limited to `branch_user` and `manager_id` | Workspace membership; BranchAccess; BranchPolicy | Cross-branch manager test |
| User requests a private file direct URL | Storage IDOR | 404/403; signed link or entity policy required | FileItemPolicy; OwnerResolver; storage route middleware | Private-file direct URL tests |

All denied requests should produce an activity-log record where sensitive or mutating access is involved. Tests must avoid relying only on hidden UI elements.

## 9. Unresolved authorization decisions

| ID | Decision | Default used above |
|---|---|---|
| UD-01 | Manager authority model | `manager_id` + policies |
| UD-02 | Role mapping | New roles, Admin = System Administrator |
| UD-06 | Lease approval by manager | Yes |
| UD-12 | Receptionist/finance separation; reviewer independence | As in matrix |
| New | May Specialists see *unmasked* owner/client ID numbers? | Yes, branch-limited (needed for lease drafting). Confirm |
| New | Can a Manager of branch A view cross-branch client history for a client who applied to branch B? | No, only application-level data (BAC-05) |
