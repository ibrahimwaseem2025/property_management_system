# Architecture Decision Records

Status values: **accepted** (supported by the project brief and/or verified implementation), **proposed** (recommended, awaiting owner approval). No ADR below is marked accepted without evidence. Related unresolved items are `UD-nn` in `requirements/business-rules.md`.

| ID | Title | Status |
|---|---|---|
| ADR-001 | Workspace versus branch separation | accepted |
| ADR-002 | Single-workspace deployment mode | proposed |
| ADR-003 | Owners and clients as users with profile tables and a portal | proposed |
| ADR-004 | Role model and super-admin restriction | proposed |
| ADR-005 | Branch authorization: manager_id as single source, policies and scopes | proposed |
| ADR-006 | Property ownership, branch assignment and status model | proposed |
| ADR-007 | Application lifecycle as the single funnel to a lease | proposed |
| ADR-008 | Lease lifecycle, versioning and approval | proposed |
| ADR-009 | Financial ledger: charges and append-only payments | proposed |
| ADR-010 | Digital signature handling | proposed |
| ADR-011 | Data visibility and anonymisation | proposed |
| ADR-012 | Staff-mediated communication | proposed |
| ADR-013 | Notification channels and scheduling | proposed |
| ADR-014 | File storage reuse for property, lease and maintenance media | proposed |
| ADR-015 | Demo Equipment modules | proposed |
| ADR-016 | Policies for new modules | proposed |
| ADR-017 | Reporting from operational tables | proposed |

---

## ADR-001 Workspace versus branch separation — accepted
- **Context:** Starter kit is multi-tenant by workspace. The business is one company with three branches (Malé, Hulhumalé, Villingili). Phase 1 implemented `branches` as rows with `workspace_id`.
- **Problem:** Should each branch be its own workspace?
- **Options:** (A) one workspace per branch; (B) one workspace, branches as data.
- **Decision:** B. Workspace = company; Branch = regional unit.
- **Rationale:** Staff work across branches; roles are team-scoped in Spatie (R-02), so A would triplicate roles and need role switching; managers need cross-branch reporting; the brief forbids per-branch workspaces. Phase 1 already implements B.
- **Consequences:** Branch isolation must be built explicitly (ADR-005); every branch-owned table carries `branch_id`; "multi-tenant" in the assignment is satisfied by the kit's tenant capability, with one tenant in production.

## ADR-002 Single-workspace deployment mode — proposed
- **Context:** Kit supports `WORKSPACES_ENABLED` true/false; false binds a default workspace and mounts routes at root.
- **Problem:** Which mode for production and demo?
- **Options:** (A) tenancy on, one workspace; (B) tenancy off.
- **Decision:** B (single-tenant mode) for URLs and UX, while keeping `workspace_id` on every table.
- **Rationale:** No workspace picker/URL prefix for owners and clients; keeps scalability path.
- **Consequences:** Verify that every kit feature used (chat, dashboard, files) works in mode B; tests should run in both modes for shared code.

## ADR-003 Owners and clients as users with profile tables and a portal — proposed
- **Context:** Owners/clients need login, verification, MFA; kit has one `users` table with workspace membership.
- **Problem:** Separate authentication tables, separate guard, or profiles on `users`?
- **Options:** (A) separate `owners`/`clients` auth tables; (B) `users.account_type` + `owner_profiles`/`client_profiles` + route groups; (C) roles only, no profile tables.
- **Decision:** B. External users are workspace members with role `owner`/`client`; staff app and `/portal` are separate route groups and layouts.
- **Rationale:** Reuses Fortify, verification, 2FA, ban, notifications, chat; avoids duplicated auth (brief rule). Profile tables hold identity/bank/preferences cleanly; C would overload `users`.
- **Consequences:** Must filter by `account_type` in all member lists, chat pickers, branch staff pickers and dashboard counts (SR-17/18); `account_type` immutable; membership alone no longer implies staff.

## ADR-004 Role model and super-admin restriction — proposed
- **Context:** Kit roles Admin/Editor/User; `is_super_admin` bypasses via `Gate::before`.
- **Options:** (A) map actors to existing roles; (B) add six actor roles; (C) permissions without roles.
- **Decision:** B; `Admin` = System Administrator; `is_super_admin` reserved for platform operator.
- **Rationale:** Matrix needs distinct roles; super-admin bypass would defeat branch rules and audit (R-01).
- **Consequences:** Seeder + data migration; `manage branches` removed from Editor; tests for matrix (SR-04).

## ADR-005 Branch authorization — proposed (resolves audit gap)
- **Context:** Phase 1 gives any Admin/Editor control of all branches; manager is data only.
- **Problem:** How to make branch managers and staff branch-aware without duplicating truth?
- **Options:** (A) `is_manager` on `branch_user`; (B) keep `branches.manager_id` as the only manager source, derive authority in code; (C) global Eloquent scope on `branch_id`.
- **Decision:** B plus explicit `BranchAccess` service, `visibleTo` scopes and policies. Reject C.
- **Rationale:** `manager_id` exists and is already constrained to staff; adding A creates two sources that can disagree. C hides rows from Admin/multi-branch staff and from reports (R-03 notes ORM filtering is defence in depth, not a boundary).
- **Consequences:** A user can manage several branches; no schema change; tests for every module pair of branches. **Needs owner approval (UD-01).**

## ADR-006 Property ownership, branch assignment and status model — proposed
- **Decision:** `properties.owner_profile_id`; `branch_id` derived from `districts.branch_id`; two independent status columns (`verification_status`, `availability_status`); listable only when approved + available; `rented` set only by lease activation (UD-05).
- **Options considered:** single combined status; separate availability table; owner chooses branch.
- **Rationale:** Combining statuses creates invalid states (approved-but-rented-but-under-review); owner-chosen branch breaks AR-08 auto-match; availability table is over-engineering.
- **Consequences:** District master data must exist before property registration; branch reassignment is Admin-only (BR-26).

## ADR-007 Application lifecycle as single funnel — proposed
- **Decision:** A lease requires an approved `rental_application` (source: client portal, staff match, walk-in). Multiple open applications per client allowed with cap; one per client-property.
- **Rationale:** One audited path for FR-1; staff-initiated matches create an application too; cap and partial unique index protect data.
- **Consequences:** Matchmaker results are suggestions (`property_matches`), not decisions; `not_selected` handled at lease activation (BR-35).

## ADR-008 Lease lifecycle, versioning and approval — proposed
- **Decision:** States draft → pending_approval → awaiting_signatures → active → expired/terminated/cancelled; terms frozen at `awaiting_signatures`; edits create a new `version` and void signatures; manager approval (UD-06); one live lease per property via partial unique index; renewals are new leases.
- **Rationale:** Prevents signing a document that later changes; keeps history; four-eyes control.
- **Consequences:** Contract PDF + hash per version; services own transitions.

## ADR-009 Financial ledger — proposed
- **Context:** Assignment needs rent, advance/deposit, payment method, client payment tracking, owner earnings. No gateway specified.
- **Options:** (A) single `payments` table with status and edits; (B) charges + append-only payments, corrections by reversal; (C) full double-entry accounting.
- **Decision:** B. Deposit = charge type + liability semantics; payouts computed monthly per lease; no gateway.
- **Rationale:** Auditable and simple; C is over-engineering for scope; A allows silent edits.
- **Consequences:** Derived balances; reversal workflow; receipt numbering; fee model needs approval (UD-03); currency MVR (UD-13).

## ADR-010 Digital signature handling — proposed
- **Context:** AR-23 dual digital sign-offs; Maldives Electronic Transactions Act (2022) recognises e-signatures (secondary sources only, R-06).
- **Options:** (A) tick-box consent only; (B) in-app typed/drawn signature with identity re-check, content hash, IP/UA/time and consent version; (C) third-party accredited e-signature provider.
- **Decision:** B for the coursework system; keep the table model compatible with C later.
- **Rationale:** Provides evidence of intent and integrity without external dependency.
- **Consequences:** **Do not claim legal enforceability** until the statute and tenancy-law requirements are checked (UD-09, UD-10).

## ADR-011 Data visibility and anonymisation — proposed
- **Decision:** Server-side field whitelists per role; owners get aggregates and owner-safe summaries only; sensitive fields encrypted and masked; clients cannot see exact address before viewing (UD-16).
- **Rationale:** AR-10/12 require anonymity; R-08 privacy-by-design; prevents circumventing the agency.
- **Consequences:** Resource/DTO classes per audience; tests on payload keys.

## ADR-012 Staff-mediated communication — proposed
- **Decision:** Extend `conversations` with `kind`, `context_type/id`, `branch_id`; mediated threads always include a staff participant; no direct owner↔client chat; external users cannot create free-form conversations.
- **Rationale:** AR-16; baseline chat authorises by shared membership, which would expose external users to each other.
- **Consequences:** Chat controller changes; UD-11 chooses staff-in-thread over pre-approval.

## ADR-013 Notification channels and scheduling — proposed
- **Decision:** Use the kit's notification system with queued `database` + `mail`; add `sms` channel only when a provider is chosen; scheduler commands for lease reminders with dedupe columns.
- **Consequences:** Queue worker and scheduler required in deployment; SMS provider and phone OTP are an open dependency (UD-new). Assignment says "SMS or Email", so email-only is acceptable and should be stated.

## ADR-014 File storage reuse — proposed
- **Decision:** Property images/docs, lease PDFs, signature images, payment proofs, maintenance photos use `file_items` with new `FileOwner` types.
- **Rationale:** Kit already supports polymorphic owners and quotas (baseline docs). **Verify** quota/visibility behaviour for external users.

## ADR-015 Demo Equipment modules — proposed
- **Decision:** Disable in the module registry now; delete before final submission (UD-18). Keep `EquipmentCategory` as a code reference only while building new lean modules.
- **Rationale:** Avoid confusion and graders mistaking demo entities for domain entities.

## ADR-016 Policies for new modules — proposed
- **Context:** Kit uses controller-level `canManageX()` checks; Laravel recommends policies for model authorization (R-01).
- **Decision:** One policy per new model; controllers call `authorize`; `BranchAccess` shared by policies.
- **Consequences:** Deliberate deviation from kit convention; keep existing modules untouched.

## ADR-017 Reporting from operational tables — proposed
- **Decision:** Reports are query classes over live tables (indexed), registered as dashboard widgets; no warehouse or materialised views initially.
- **Rationale:** ~20 staff, three branches (A-07). Revisit if queries slow down.
