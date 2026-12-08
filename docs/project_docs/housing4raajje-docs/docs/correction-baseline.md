# HOUSING_4_RAAJJE Documentation Corrections — Normative Addendum

**Status:** documentation proposal; implementation and business decisions are not verified. This addendum is the correction baseline for the package. It does not authorize database or application changes. Replace any contradictory target statements in the other project documents during the consistency pass; do not relabel a proposal as implemented without checking source code.

## 1. Architecture and tenancy (A01–A06)

- **Workspace is the organisation and tenant boundary.** Keep workspace functionality enabled. Start with one Housing 4 Raajje Workspace; do not set `WORKSPACES_ENABLED=false` or remove/bypass workspace resolution unless repository inspection demonstrates a blocker and an ADR records it. ADR-002 is superseded by this proposal pending owner approval.
- **Hierarchy:** `Workspace → Branch → branch-scoped business records`; `User` is an authenticated identity. Malé, Hulhumalé and Villingili are branches inside the same workspace.
- Workspace membership supplies workspace context to staff, Owners and Clients. Membership is not staff status. Owner/Client profiles and workspace-scoped roles identify their domain participation; they do not get `branch_user` rows merely by joining the workspace.
- `branch_user` is the authoritative many-to-many relationship for staff operational branch membership. A manager must also be a staff member of that branch. Assigning `branches.manager_id` and its `branch_user` membership must be atomic; removing membership must clear/reassign manager first.
- Separate authorization concerns: workspace resolution/membership and workspace-scoped Spatie permission answer whether the identity belongs to the organisation and may perform an action; `BranchAccess`/policy checks establish the staff member's branch membership; ownership policies scope external users to their own profile and records. Permissions never imply branch membership.
- Do not use global `users.account_type` as an assumed design. Prefer workspace-scoped role membership (`staff`, `owner`, `client`) plus the applicable owner/client profile. An account may participate in different workspaces/contexts without a global classification. Confirm kit constraints before adoption; record a decision if a global field is technically required.

## 2. Relational integrity and schema baseline (DB01–DB12)

### Tenant and branch invariants

Business tables carry `workspace_id`; branch-owned tables also carry `branch_id`. Where a row references another tenant-owned or branch-owned row, enforce same-tenant/same-branch references using composite keys/FKs where practical (for example parent `UNIQUE(workspace_id,id)` and child FK `(workspace_id,parent_id)`). For branch children, carry/validate `(workspace_id,branch_id,parent_id)` against the parent. If the chosen engine/schema cannot express an invariant, validate in a domain service inside the transaction and test cross-scope attempts; never rely only on UI filtering. Workspace deletion must not cascade away contracts, payments, audit or maintenance history; use archival/restricted deletion and a documented retention process.

### Identity, leases and applications

- Use a shared `identity_registry` (workspace, normalized identity hash, encrypted identity value/reference, subject profile type/id, timestamps) to enforce national-ID/passport uniqueness across Owner and Client profiles. The hash is a keyed blind index, not the plaintext identifier. Require registry/profile changes to be transactional. Confirm legal basis and retention before collection.
- `leases` is the aggregate/current lifecycle. Add immutable `lease_versions` with `(lease_id,version_number)` unique, terms JSON snapshot, generated contract `file_item_id`, SHA-256 hash, creator and creation timestamp. A correction creates a new version; never rewrite a version already signed.
- `lease_signatures` references `lease_version_id` (FK), signer identity/role, status, consent evidence, signed timestamp, document hash and audit metadata. Unique `(lease_version_id,signer_role)` for current party roles. Activation requires both required parties to have signed the exact current version and matching hash.
- Applications are historical records. A uniqueness rule must only prevent simultaneous open applications, not later resubmission: partial unique on `(client_profile_id,property_id)` for the explicitly listed open statuses; rejected, withdrawn, expired and not-selected history remains. A new submission after a terminal state creates a new row (or a new explicit attempt number); it does not overwrite history.

### Financial integrity

- Monetary columns use exact `NUMERIC(12,2)` (or justified precision), never float; every monetary entity records ISO currency (initial MVR is **proposed**, pending confirmation). Validate non-negative amounts and currency consistency.
- `lease_charges` represent receivables, with period start/end and type. Partial receipts are allowed; outstanding is `charge amount - effective allocations`. Reject an allocation above outstanding under row lock/transaction. Do not equate a payment attempt with a confirmed receipt: record method, external reference, confirmation state and actor/time.
- Keep an append-only transaction history. Refunds and reversals are new linked transactions with reason, actor, timestamp and original transaction reference; do not edit/delete settled rows. Deposit receipts are tracked separately as a deposit charge/liability; refund cannot exceed net deposit received. Reversal/refund must recompute outstanding and payout balances.
- Define advance rent by allocating it to explicit rental periods (period start/end on charge or allocation); do not silently apply it to an unspecified future balance. Receipt numbers are generated server-side and protected by a unique constraint, with collision-safe sequence/transaction semantics.
- Decide whether charge status is stored or derived; baseline proposal: derive `due/partially_paid/paid/overdue` from amount, effective confirmed transactions and due date, and persist only exceptional lifecycle status such as `void`. Diagrams/data dictionary must match this choice.
- Management-fee rate and payout basis remain pending confirmation; do not present 10% as approved. If approved, snapshot rate and calculation basis on the lease, define rounding, rent-period attribution, refunds/reversals and payout approval/payment states.

### Constraints, deletion and migrations

- PostgreSQL unique indexes treat NULL values as distinct by default. For nullable uniqueness use a partial unique index (`WHERE column IS NOT NULL`) or `NULLS NOT DISTINCT` only when supported by the deployed PostgreSQL version; document engine/version and migration syntax. Do not assume portability to another engine.
- Use RESTRICT/NO ACTION for legal, financial, application and maintenance history references; soft-delete/archive business entities. CASCADE only for disposable dependent rows (e.g. pivot rows or unsubmitted draft-only children) after explicit review. Never cascade-delete payments, signed versions, signatures, leases, payout evidence or maintenance history.
- Migration dependency order: workspace/branch prerequisites → identity registry and party profiles → districts/master data → properties/reviews → applications and matches → viewings/feedback (application FK must already exist, or add it afterward) → leases → lease_versions → signatures → charges → payments/refunds/reversals → payouts → maintenance/updates → inquiries/conversation extensions. Create every referenced table before its FK, including `file_items`; apply indexes/partial constraints after base tables. Update rollback order in reverse.

## 3. Pending business decisions (BR01–BR08)

These are **Pending confirmation**, not requirements or defaults:

| ID | Decision that needs an accountable answer | Safe documentation treatment until confirmed |
|---|---|---|
| BR01 | Minimum registration age / 18+ enforcement | No age gate; label as unresolved; legal review before enforcement. |
| BR02 | Registration branch selected by user or assigned by staff | Do not imply self-selection or assignment; require workspace membership independently. |
| BR03 | Online listing impressions versus in-person property viewings | Name separate metrics; only completed scheduled viewing counts as an actual viewing. |
| BR04 | Which rental periods advance rent covers | Require explicit period allocation; period policy pending. |
| BR05 | Whether a 10% management fee is approved | Pending; remove as approved fee from requirements/prototype or mark illustrative only. |
| BR06 | Payroll/salary scope | Pending; no payroll feature claim until confirmed. |
| BR07 | Owner/Client access before verification/approval | Specify restricted states and allowed screens/fields only after policy confirmation; deny sensitive actions meanwhile. |
| BR08 | Availability during applications/reservations/leases | Keep verification and availability as separate states; define reservation/hold transition and expiry before implementation. |

## 4. Workflow and diagram alignment

Registration: create a pending identity/profile, send email verification, verify phone only through a configured OTP channel or explicitly documented staff procedure, then perform any required profile review; account activation/matchability occurs only after the required checks. Do not claim that email, phone and approval order is settled beyond this proposed sequence.

Property verification and availability are independent state machines. Approval makes a property eligible for listing only when availability rules also permit it. Applications transition through submitted → under review → approved/rejected/withdrawn; resubmission after a terminal rejection is a new historical application. A viewing may be linked to an application (`application_id` nullable for a direct viewing request); scheduling does not itself approve an application. Lease draft creation requires an approved application; signature and activation refer to an immutable version. Maintenance updates are append-only history; correction is a new update, not deletion.

Correct SYS-04 so the direction is `Application → Viewing` (an application may have zero or more viewings; a viewing may optionally reference one application), not a claim that a viewing creates an application. Keep all diagram cardinalities aligned with physical FKs.

Lease workflow must show version generation, file/hash creation, party signatures against that `lease_version_id`, verification that both signatures target the current version, and version renewal/voiding upon a permitted pre-activation edit. Payment workflow must show partial receipts, confirmation, allocations to periods, reversals/refunds as linked transactions, and derived balance/status. Branch workflow must show workspace context, workspace member, staff membership in `branch_user`, and manager membership requirement.

## 5. Security enforcement scenarios

| Scenario | Expected result | Enforcement boundary |
|---|---|---|
| Malé staff requests Hulhumalé-only record | Deny (404 where existence leakage matters) | Workspace middleware first; `BranchAccess` + policy + scoped query; tests. |
| User from another Workspace requests a property | Deny | ResolveWorkspace/tenant scope and composite tenant FK invariant; policy defense-in-depth. |
| Owner requests another Owner's property | Deny | Owner policy checks authenticated user through owner profile; query scope. |
| Client requests another Client's application | Deny | Application policy checks client profile ownership, not role permission alone. |
| User edits signed lease terms | Deny mutation of signed version; permitted change creates a new version and requires fresh signatures | Policy plus `LeaseLifecycle` service; immutable snapshot/hash; audit log. |
| Staff edits/deletes payment history | Deny | Permission/policy plus append-only `PaymentRecorder`; reversal/refund transaction only; DB grants/constraints where feasible; audit. |
| Manager operates branch without membership | Deny, including manager-only actions | Require manager_id and `branch_user` consistency; permission is insufficient without `BranchAccess`. |
| Direct URL to private file | Deny absent authorization | Private storage/no public URL; authenticated download controller authorizes owning entity and tenant/branch/ownership policy. |

Authentication (identity and session) is distinct from workspace isolation, branch authorization, role permission, record ownership and field-level disclosure. Apply the relevant checks in that order; never use role checks as a substitute for object scoping.

## 6. Requirements, UI, research and audit rules

- Tag each requirement/use case as **Implemented (verified in code)**, **Planned**, **Deferred**, or **Unresolved**. Starter-kit capability is not proof of a property-domain feature. Correct UC-23's status after checking its text and source; distinguish Equipment demo/reference functionality from Property Management.
- Maintain a traceability row for each important use case to requirement IDs, workflow, entities, authorization policy and verification evidence. Every business rule maps to a workflow or validation/test requirement.
- Prototype status is **Pending confirmation**; record approver/date/evidence only when supplied. Prototype review must resolve exact address/owner phone disclosure, MFA wording and illustrative fee display. Project plan includes prototype approval before development and final screenshot comparison against approved prototype (assignment threshold: ≥80%, if confirmed in assignment source).
- Research must cite primary Maldives legal sources and exact provisions for the Residential Tenancy Act and Electronic Transactions Act. Separate verified text from interpretation and recommendation. Do not hardcode age, tenancy term, registration or signature-validity restrictions without legal evidence. Cite actual Laravel, Spatie, PostgreSQL and OWASP versions used; do not claim a version until checked.

## 7. Data dictionary and validation checklist

For every proposed table, document each column's SQL type/precision, nullability, PK/FK target, unique/check constraints, default, indexes, business purpose and validation. Add table-level ownership columns: workspace owner (`workspace_id`), branch owner (`branch_id` or explicitly workspace-only), and record owner/profile where applicable. Include `lease_versions`, `identity_registry`, payment allocation/refund/reversal representation, and exact signature version FK. Record same-workspace/same-branch composite constraints and null-unique behavior. The dictionary, ERDs, migrations, workflows and policies must use identical entity and column names.

Before marking diagrams complete, render every Mermaid diagram and PlantUML source; record renderer/tool version and result. A parser pass alone is not rendering validation. The consistency audit must check all 19 package documents, unresolved decision labels, cardinalities, migration order and status claims. This is a review checklist, not a claim that rendering or source inspection has already occurred.

## 8. Correction sequence and implementation boundary

1. Architecture and ADR-002/roles/membership.
2. Physical schema, cross-tenant constraints, identity registry, lease versions and financial rules.
3. Confirm BR01–BR08 and align workflows.
4. Reconcile diagrams, dictionary, security, requirements/use cases, UI, research and project plan.
5. Render and audit the complete package; publish a change report.

This addendum changes documentation only. Do not implement migrations or claim these target rules exist until source-code verification and business/legal confirmations are complete.
