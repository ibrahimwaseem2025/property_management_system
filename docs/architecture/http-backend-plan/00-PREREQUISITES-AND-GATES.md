# 00 — PREREQUISITES AND GATES

> Cross-cutting facts that must be true before W1–W5 HTTP work starts. Every claim is
> verified against the repository at `dev @ f6fdf74` unless marked `UNVERIFIED`.
> Where the architecture corpus and the tree disagree, the conflict is recorded in §12.

---

## 1. Module registry requirements

- Registry rows are seeded by `database/seeders/ModuleSeeder.php` (`updateOrCreate` on
  `key`; `enabled`/`features` are only set on first create, so re-seeding preserves the
  admin's toggle). `ModuleRegistry` reads the `modules` table with a config fallback
  (`ModuleRegistry::configDefaults()`).
- `EnsureModuleEnabled` is aliased as `module` in `bootstrap/app.php`. It resolves the
  active workspace from the request attribute / `WorkspaceContext` and calls
  `abort_unless($registry->moduleEnabled($module, $workspace), 404)`. So a **disabled
  module returns 404 for its whole route group, per workspace** (platform flag + workspace
  override + parent cascade).
- Routes are gated by `->middleware('module:<key>')` per request; never by
  `if (enabled) Route::…` (route cache would freeze the toggle).

## 2. Exact module keys, permissions and gates (verified)

| Domain | Module key | Seeded in `ModuleSeeder`? | Config file | Route gate |
|---|---|---|---|---|
| Acquisition (W1) | `acquisition` | **Yes** (`morph_alias = client_inquiry`, `files=false`, `log=true`) | `config/acquisition.php` | `module:acquisition` |
| Viewings (W2) | **no dedicated module row** | **No** — viewings rides the acquisition module (`tests/Feature/Viewings/ViewingSeederTest.php`: "seeds the two viewing permissions without a separate module row") | `config/viewings.php` exists | `module:acquisition` |
| Leases (W3) | `leases` | **Yes** (`morph_alias = lease`, `files=true`, `log=true`) | `config/leases.php` | `module:leases` |
| Finance (W4) | `finance` | **Yes** (`morph_alias = owner_payout`, `files=true`, `log=true`) | `config/finance.php` | `module:finance` |
| Maintenance (W5) | `maintenance` | **Yes** (`morph_alias = maintenance_request`, `files=true`, `log=true`) | `config/maintenance.php` | `module:maintenance` |

**Verified permissions** (`database/seeders/RoleAndPermissionSeeder.php`, exact strings):

- Acquisition: `view inquiries`, `manage inquiries`, `manage matches`, `manage applications`
- Viewings: `manage viewings`, `record viewing feedback`
- Leases: `view leases`, `manage leases`, `approve leases`
- Finance: `view finance`, `record payments`, `manage allocations`, `manage deposits`, `manage fees`, `approve payouts`
- Maintenance: `view maintenance`, `manage maintenance`, `record maintenance costs`

Role assignments (same file): `Admin` holds all; `Branch Manager` holds every permission
above; `Staff` holds every one **except** `approve leases` and `approve payouts` (the
four-eyes gaps) and `publish listings`; `Receptionist` holds `view/manage inquiries`,
`manage viewings`, `view leases`, `view maintenance` (read-only), `view listings`,
`view properties` — no financial permission, no `record viewing feedback`; `Owner` and
`Client` hold only `view dashboard` and `manage profile` (all their domain access is
identity-based, never permission-based).

**Prerequisite verdict:** the module rows and permission identifiers already exist. No
new module row or permission is required for W1, W3, W4, W5. W2 must be mounted under
`module:acquisition`. Do not invent new keys.

## 3. Branch authorization (`BranchAccess`) and policy wiring

**Current wiring (verified by `grep -rln BranchAccess app/`):**

- `app/Domains/Branches/Services/BranchAccess.php` (service)
- `app/Domains/Property/Policies/PropertyPolicy.php` + `PropertyController.php`
- `app/Domains/Listings/Policies/ListingPolicy.php` + `ListingController.php`
- Everywhere else, references are **docblock comments only** (`[GATED UD-01]`), not code.

`BranchAccess` semantics (`BranchAccess.php`):
- `isUnrestricted($user, $workspaceId)` → true for `isSuperAdmin()` or workspace `Admin`
  role (role checked under an explicit permissions-team id).
- `branchIdsFor` → `null` if unrestricted; otherwise the ids from `branch_user` for that
  workspace; **empty list = deny-by-default** (unassigned/branchless staff see nothing).
- `canAccess($user, ?int $branchId, int $workspaceId)` → unrestricted true; branch-less
  row false for restricted staff.
- `scopeVisibleTo($query, $user, $workspaceId)` scopes `branch_id` to the allow-list.
- `visibleBranches($user, $workspaceId)` returns `[{id, name}]` for branch-aware UIs.

**Policies that do NOT yet use `BranchAccess` (prerequisite work for the domains):**

| File | Current staff gate | Branch gate needed |
|---|---|---|
| `Acquisition/Policies/ClientInquiryPolicy.php` (view/manage) | `view/manage inquiries` + workspace | `canAccess($user, $inquiry->branch_id, …)` on staff paths; controller index scoped by branch |
| `Acquisition/Policies/RentalApplicationPolicy.php` (view/manage) | `manage applications` + workspace | `canAccess($user, $application->branch_id, …)`; `viewOwn`/`withdrawOwn` stay identity-based |
| `Acquisition/Policies/PropertyMatchPolicy.php` (view/manage) | `manage matches` + workspace | branch derives from the listing (`PropertyMatch` has no `branch_id` column — resolve via `listing->branch_id`) |
| `Viewings/Policies/ViewingPolicy.php` (view/manage/complete/recordFeedback) | `manage viewings` / `record viewing feedback` + workspace | `canAccess($user, $viewing->branch_id, …)` |
| `Leases/Policies/LeasePolicy.php` (view/manage/approve) | `view/manage/approve leases` + workspace | `canAccess($user, $lease->branch_id, …)` on staff paths; `viewOwn`/`sign` untouched |
| `Leases/Policies/LeaseDocumentPolicy.php` / `LeaseSignaturePolicy.php` | staff read via lease perms; party own-row | branch check on staff paths only (party path identity-based) |
| `Finance/Policies/*.php` (Payment, RentSchedule, PaymentAllocation, SecurityDeposit, ManagementFee, OwnerPayout) | permission + workspace only | staff paths need `BranchAccess` on `branch_id`; client/owner `viewOwn` untouched. NOTE `OwnerPayoutPolicy` docblock claims branch scoped but code does not use `BranchAccess` |
| `Maintenance/Policies/MaintenanceRequestPolicy.php` / `MaintenanceCostPolicy.php` | permission + workspace | staff paths need `canAccess($user, $request->branch_id, …)`; `viewOwn` untouched |

**Existing specialised branch rules that must be preserved (do not replace them):**

- `PaymentRecorder::assertRecorderOnLeaseBranch()` — BR-76: recording requires the
  recorder to be assigned to the lease's branch (super admin bypass); raises
  `AuthorizationException`.
- `Payment::scopeVisibleTo($query, $user)` and `OwnerPayout::scopeVisibleTo($query, $user)`
  — BR-77 ledger scopes read `$user->branches()`. **Audit risk (flagged):** both return
  `whereRaw('1 = 0')` when `$user->isSuperAdmin() || $branchIds->isEmpty()`. That means an
  unrestricted super admin with no `branch_user` rows sees zero rows through these scopes,
  and a workspace `Admin` role holder is not exempted the way `BranchAccess` exempts them.
  Before using these scopes in an HTTP index, the implementation must reconcile them with
  `BranchAccess` (use `BranchAccess::branchIdsFor()` semantics or verify the intended
  behaviour). Marked **OPEN — verify with tests**, do not silently change ledger logic.

**Prerequisite verdict:** W1–W5 policy files need `BranchAccess` integration on their
staff paths before (or in the same change as) their HTTP routes. This is the single
largest prerequisite across all five domains. `Owner`/`Client` identity paths must not be
routed through `BranchAccess`.

## 4. Workspace isolation requirements

- Middleware chain: `ResolveWorkspace` (multi-tenant, `/w/{workspace}`) or
  `BindDefaultWorkspace` (single-tenant) loads the workspace, rejects non-`active`
  workspaces with 403, verifies membership (super admin bypasses), sets
  `WorkspaceContext` (which also sets Spatie's permissions team id) and restores the
  previous context after the request (`runFor()`).
- `BelongsToWorkspace` global scope filters every workspace-scoped model to
  `WorkspaceContext::id()` and stamps `workspace_id` on create when no workspace is active
  it is inert (central/admin routes).
- Route-model binding is resolved inside the active workspace scope, so a foreign
  workspace row 404s before the controller. Policies still carry the explicit
  `workspace_id` backstop (copy `ListingPolicy::belongsToUserWorkspace`).
- Every index query must remain scoped by the global scope **and** intersect any
  user-supplied `branch_id`/workspace-sensitive filter with the server-side allow-list.
- `exists:`/`unique:` validation runs on the default connection — validate tenant rows
  with a closure or `Rule::exists(...)->where('workspace_id', $workspaceId)` so a foreign
  workspace id can never be accepted.
- Composite FKs `(workspace_id, parent_id)` are physically enforced (R9 integrity suites);
  do not weaken migrations.

## 5. Shared HTTP conventions

See `07-HTTP-CONTRACT-STANDARDS.md` (authoritative for all domain work):
route file and naming, thin controllers, FormRequest rules, policy status codes (403 on
unpermitted index, 404 on denied/missing row), Inertia response shape, pagination shape,
explicit row shapers, `BroadcastsResourceChanges`, and Pest test structure.

## 6. FormRequest validation conventions

- Location `app/Domains/<Domain>/Http/Requests/` (new directory per domain).
- Shape validation in the request; business gates in the service.
- Enum fields accept only the values in the verified enum classes (`in:` rule from
  `Enum::cases()`); never invent values.
- Tenant/ownership existence checks scoped to the active workspace with closure rules.
- The reference Listings implementation uses inline validation for a single `reason`
  field; multi-field writes use FormRequests (see §5 of `07`).

## 7. Response and error contracts

The complete matrix is in `07-HTTP-CONTRACT-STANDARDS.md` §8. Summary:

- 422 — validation failures and service `ValidationException` (business gates); typed
  `Invalid<Domain>Transition` is caught by the controller and converted to a 422
  `ValidationException` (never a 500).
- 404 — denied row on show/mutation, foreign workspace, cross-branch (restricted staff),
  missing binding, disabled module.
- 403 — authenticated staff index without the required list permission; non-member or
  inactive workspace at `ResolveWorkspace`; BR-76 branch mismatch in `PaymentRecorder`
  (`AuthorizationException`).
- 401/redirect — unauthenticated (JSON 401 vs web login redirect).
- Missing resources: route model binding → 404. Do not invent a resource when absent.

## 8. Ledger integrity requirements

Verified implementations that HTTP controllers must reuse unchanged:

- **Append-only money models:** `Payment` uses `PaymentBuilder` overriding `delete()` and
  `forceDelete()` (throws); `PaymentAllocation` is unique per `(payment, schedule)` and
  reversed, never deleted; `DepositTransaction`, `OwnerPayoutItem`, `OwnerPayoutStatusHistory`
  and the `*_status_history` tables are created-at-only (`const UPDATED_AT = null`).
  `PaymentRecorder::record()` is the sole writer for payments; `AllocationService`
  owns allocation writes; `DepositService` owns deposit movements/refunds.
- **No `payments.status` column** (verified in `2026_07_01_000100_create_payments_table.php`
  and `Payment::$casts`). A payment has `type` (`payment|reversal|refund`), `amount`,
  `method`, `external_reference`, `paid_at`, `parent_payment_id`, `proof_file_item_id`,
  `notes`, `receipt_number`. Paid/partial/overdue status is derived on
  `rent_schedules.status` (`pending|partial|settled|void`). Do **not** add or expect a
  payment `status` column.
- **Two-sided caps:** `AllocationService::allocate()` locks the payment and open schedules
  (`lockForUpdate`), never exceeds the unallocated payment remainder (`availableAmount`),
  never exceeds the schedule's outstanding room, and re-derives schedule status.
  Reversal always writes a new row / soft-reversal; never edits the original.
- **Deposit dual-ledger (BR-74):** `SecurityDeposit` cached totals are asserted against
  `deposit_transactions` inside the writing transaction; `refund()` requires
  `approve payouts`, caps at `total_deposited`, writes both the deposit movement and a
  cash-side refund `Payment` atomically.
- **Fees (U5/UD-03):** `FeeCalculator` bills from the property's active
  `property_management_agreements`; no universal rate. One active fee per lease-period
  (partial unique).
- **Payouts (BR-77):** `PayoutCalculator` walks `calculated → approved → paid | void`;
  `approve()` requires `approve payouts`; `markPaid()` stamps the bank reference;
  `paid` is locked from voiding; one live payout per lease-period (partial unique).
  `generateStatement()` renders the anonymised `OwnerStatementPayload`.
- **Sequence allocation:** `ReferenceAllocator` with `workspace_sequences` (race-safe,
  transaction-bound); sequence types include `inquiry`, `application`, `viewing`, `lease`,
  `payment`, `deposit`, `payout`. Receipts `RCP-<branch>-<n>`, payouts
  `PYT-<branch>-<n>`, leases `LSE-<branch>-<n>`, etc. (config per domain).
- **Concurrency:** use existing conditional-claim/row-lock protections; do not add HTTP
  idempotency tables. Where a double-submit has no existing guard, document it in the
  domain doc and add a test for the existing guard's behaviour rather than inventing one.

## 9. Four-eyes restrictions (UD-06 / BR-52 / BR-74 / BR-77)

| Gate | Where enforced (verified) | HTTP consequence |
|---|---|---|
| Lease approval (BR-52) | `LeaseLifecycle::approve()`: only from `draft`; `executing_staff_user_id !== approver`; `LeasePolicy::approve` requires `approve leases` (Staff lacks it) | self-approval → 422; Staff without permission → 404/403 |
| Lease terminate (BR-58) | `LeaseLifecycle::terminate()`; `LeasePolicy::approve` (`approve leases`) | Staff denied |
| Payout approval (BR-77) | `PayoutCalculator::approve()` checks `hasPermissionTo('approve payouts')`; `OwnerPayoutPolicy::approve` | Staff lacks permission → denied |
| Deposit refund (BR-74) | `DepositService::refund()` checks `approve payouts`; `SecurityDepositPolicy::approvePayout` | Staff denied |
| Maintenance cost approval (UD-06) | `MaintenanceLifecycle::approveCost()` refuses self-approval (`MaintenanceCostApprovalDenied`); approved rows immutable | self-approval → 422; cost approved by different staff |
| Listing publish | `ListingPolicy::publish` (`publish listings`; Staff lacks it) | Staff denied (EXISTING) |

Controllers must not add alternative approval paths and must not catch four-eyes errors
into a 500 — map them into 422 validation responses.

## 10. Privacy and anonymization requirements

- **BR-15** — `MatchmakerService` reads only `ClientPreference::matchingCriteria()`;
  demographic fields (`sex`, `date_of_birth`) are never read (static source scan test
  exists in `tests/Feature/Acquisition/MatchmakerTest.php`). Do not expose client
  demographics in match payloads.
- **UD-17** — owner viewing insights (`OwnerInsightsQuery::forOwner`) disclose
  `reason_percentages` only when `reason_responses >= viewing_feedback_min_responses`
  (AppSetting, default **3**, minimum cohort of 3) and return
  `percentages_disclosed`; the timeline is exactly `date`, `interested`,
  `owner_summary`. Raw `comments`, client name and client profile id never cross the
  boundary.
- **Owner statement (`OwnerStatementPayload`)** — explicit `tenant.label = 'Tenant (anonymised)'`,
  line descriptions are receipt references / fee labels; no tenant names; `generateStatement`
  stores the PDF as a `FileItem` owned by the payout.
- **BR-84** — messaging is mediated only through the Chat domain
  (`MediatedConversationService`); W-series HTTP must not add direct owner↔client contact
  surfaces. Page requirements asking for direct owner/tenant messaging are conflicts (§12).
- **Maintenance visibility (BR-82)** — `MaintenanceUpdate.visibility` (`public|internal`);
  portal payloads use `MaintenanceRequest::updatesFor(...)` (visibility-filtered) and
  enforce `is_owner_visible` / `is_client_visible`. Staff see all updates. Do not expose
  internal updates, cost/assignee internals to owner/client payloads unless the
  requirement + policy allow them.
- **Cross-role exposure:** staff list payloads may contain client/owner contact details
  only behind the profile permissions (`view client profiles`, `view owner profiles`,
  `view owner sensitive data`); owner/client surfaces must not include other parties'
  PII. Owner-facing lease pages must show tenant identity only after signature allowed by
  the policy (owner-dashboard story) — treat the exact reveal rule as an open policy
  detail, do not invent fields.

## 11. External integration blockers

| Integration | State | Evidence |
|---|---|---|
| Email (MJML templates, delivery logging) | **Implemented** — `DeliveryLoggedMailChannel`, `notification_delivery_logs` | `AGENTS.md` Notifications; `AppServiceProvider` |
| Reverb broadcasts / Echo | **Implemented** (graceful no-op when down) | `AGENTS.md` Real-time |
| Gotenberg (contract/statement PDF) | **Implemented**, `LocalContractPdfEngine` in local/testing (fake in tests) | `AppServiceProvider` binding of `ContractPdfEngine` |
| SMS (FR-2) | **BLOCKED — UD-11** — `SmsGateway` contract exists, no provider bound; `DeliveryLogger::sendSms` logs identically to mail but with no provider bound nothing is attempted/no row written | `docs/decisions/DECISIONS.md` (recovered copy) UD-11; `AGENTS.md` |
| Payment gateway | Not chosen / not implemented — payments are recorded manually with method + external reference + proof file | `config/finance.php`, `PaymentRecorder` |
| Qualified e-signature provider | Not chosen — signatures are typed-name/drawn evidence bound to the document SHA-256; not a qualified certificate | `SignatureService`, `ContractGenerator` |
| Error in ownership of `Payment::scopeVisibleTo` / `OwnerPayout::scopeVisibleTo` (super-admin/Admin-role handling) | **OPEN — verify** before trusting those scopes in an HTTP index | §3 above |

**Functionality implementable independently of the SMS provider:** everything in W1–W5.
The submission/approval/signature/payment flows already emit in-app + email notifications;
SMS is additive and blocked only on provider selection. HTTP work must not block on UD-11;
it must simply not claim SMS delivery.

## 12. Conflicts between page requirements and authoritative decisions

| # | Conflict | Evidence | Handling rule for W-series |
|---|---|---|---|
| C1 | `docs/decisions/DECISIONS.md` is **absent from the current tree**. It was deleted in commit `f6fdf74` ("document update"); the last copy is at `599aef5:docs/decisions/DECISIONS.md` (also `968e1d4`). | `git show --stat f6fdf74`; `git show 599aef5:docs/decisions/DECISIONS.md` | Treat the `599aef5` copy as the authoritative register for this work. Do **not** recreate or edit it in a backend implementation run; record the absence in the final report. |
| C2 | `docs/page_requirements/role_pages/authentication-spec.md` does not exist. Only `docs/page_requirements/global/authentication_spec.md` exists (f6fdf74 moved it). | `find docs/page_requirements`; `git show --stat f6fdf74` | Trace auth requirements against `global/authentication_spec.md`; mark the role-page duplicate as missing. |
| C3 | Architecture doc §13 claims `BranchAccess` is already wired into Acquisition policies; the code only has docblock references there. | `grep -rln BranchAccess app/` shows only Property + Listings (+ service) | Wire `BranchAccess` as a W1–W5 prerequisite (§3). Do not claim it exists. |
| C4 | Architecture doc §15 item 4 says the `modules` registry seeds only equipment/equipment_category/branch/owner_profile/client_profile/properties/listings; `ModuleSeeder` also seeds `acquisition`, `leases`, `finance`, `maintenance`. | `database/seeders/ModuleSeeder.php` | The module rows exist; no new module seeding is required. |
| C5 | Client stories ask for **payment status labels** (pending/paid/partially paid/overdue/failed/refunded) and a Payments ledger; the schema has **no payments.status**. Paid/overdue derives from `rent_schedules.status` (`pending|partial|settled|void`) and payment `type`. | migration `2026_07_01_000100_create_payments_table.php`; `RentSchedule` enum; architecture inconsistency I-7 | Expose derived schedule status and payment kind; do not add a payment status column. Flag to frontend. |
| C6 | Owner dashboard asks for a direct **availability toggle** (Available/Rented/Under Maintenance) and property edit; design locks `rented`/`available` to the lease service and `reserved` to application approval; unit `operational_status` is the physical axis. | `ListingLifecycle` availability lockdown; `ListingAvailabilityStatus`; architecture I-8 | No owner availability setter exists. `under_maintenance`/`unavailable` changes would be a new writer (not currently implemented) — mark **BLOCKED / not defined**, do not invent. |
| C7 | Owner/client stories ask to message "tenants/owners" directly; design is mediated-only (BR-84). | `MediatedConversationService`; `AGENTS.md` Chat; architecture I-9 | Do not add direct owner↔client HTTP routes. Chat domain handles mediated conversations, gated by `CHAT_ENABLED`. |
| C8 | Owner stories mention amenities, reviews, public marketplace, support tickets; these are descoped or not modelled. | `DECISIONS.md` §3 descope list; D-4 no public marketplace; `SCHEMA-RECONCILIATION.md` (amenities NR); no `reviews`/`tickets` tables | Mark descoped in `06`; do not create backend endpoints for them. |
| C9 | MFA scope: auth spec says all staff roles; implementation enforces super admin + workspace `Admin`/`Branch Manager` when `require_2fa_for_admins` is enabled (U3 open). | `EnsureTwoFactorConfirmed`; `DECISIONS.md` U3 | Out of scope for W-series; record in traceability. |
| C10 | Role naming: AGENTS.md says "Property Specialist"; seeder seeds `Staff`. | `RoleAndPermissionSeeder.php`; architecture I-4 | Use the seeded role name `Staff` in policies/tests; page requirement "Property Specialist" maps to `Staff`. |
| C11 | `view client sensitive data` is listed in the schema doc but not seeded; client sensitive handling uses `manage client profiles` + vault paths. | `RoleAndPermissionSeeder.php`; architecture I-12 | Do not reference a nonexistent permission. |
| C12 | `OwnerPayoutPolicy` docblock states branch-scoped staff access, but the code only checks workspace + permission; branch scoping exists only in `OwnerPayout::scopeVisibleTo` (with the super-admin/Admin-role anomaly above). | `OwnerPayoutPolicy.php`; `OwnerPayout::scopeVisibleTo` | Wire `BranchAccess` explicitly in W4 and fix/verify the scope behaviour with tests. |
| C13 | Architecture doc/roadmap says viewings has a module; there is **no** `viewings` module row and `EnsureModuleEnabled` looks up `modules.enabledMap()` keys. | `ModuleSeeder.php`; `ViewingSeederTest.php` | Gate viewing routes under `module:acquisition`. |
| C14 | `DECISIONS.md` UD-17 "minimum cohort of 3" is configurable via `viewing_feedback_min_responses` (default 3) — not a hard-coded 3. | `OwnerInsightsQuery::forOwner`; `AppSetting` | Respect the setting; tests should cover both disclosed and withheld states. |

## 13. Prerequisites to complete before each W-series domain

| Domain | Must be done before/with implementation | Already true |
|---|---|---|
| W1 Acquisition | `BranchAccess` in `ClientInquiryPolicy`, `RentalApplicationPolicy`, `PropertyMatchPolicy` + branch-scoped index queries; a decision/service for `PropertyMatch` follow-up status changes (no writer exists today — see `01` §A/§H); FormRequests; routes under `module:acquisition` | Module row, permissions, policies, services, tests exist; policies registered in `AppServiceProvider` |
| W2 Viewings | `BranchAccess` in `ViewingPolicy`; client portal policy (`viewOwn` absent — see `02` §E/§H); routes under `module:acquisition`; owner insights endpoint wiring (identity-based owner profile lookup) | Module gate via acquisition, permissions, `ViewingLifecycle`, `OwnerInsightsQuery`, seeded feedback categories, tests exist |
| W3 Leases | `BranchAccess` in `LeasePolicy` staff actions (+ document/signature staff paths); routes under `module:leases`; contract PDF engine faked in tests already | Module row, permissions, `LeaseLifecycle`, `ContractGenerator`, `SignatureService`, policies, tests exist |
| W4 Finance | `BranchAccess` in finance policies; reconcile `Payment::scopeVisibleTo` / `OwnerPayout::scopeVisibleTo` with `BranchAccess` (super admin/Admin-role anomaly); define the reversal permission for `PaymentRecorder::reverse` (no policy method exists today — see `04` §E/§H); routes under `module:finance` | Module row, permissions, all services, policies, `OwnerStatementPayload`, tests exist; no `payments.status` column |
| W5 Maintenance | `BranchAccess` in `MaintenanceRequestPolicy`/`MaintenanceCostPolicy`; routes under `module:maintenance`; portal payload filtering (`updatesFor`, visibility flags) | Module row, permissions, `MaintenanceLifecycle`, policies, tests exist |

No external provider is required for any domain. UD-11 SMS is the only blocked integration
and does not gate HTTP work.

---

### Evidence index for this document

- `database/seeders/ModuleSeeder.php`, `database/seeders/RoleAndPermissionSeeder.php`
- `app/Domains/Modules/{Services/ModuleRegistry.php,Http/Middleware/EnsureModuleEnabled.php}`
- `app/Domains/Branches/Services/BranchAccess.php`
- `app/Domains/Workspaces/Http/Middleware/ResolveWorkspace.php`,
  `app/Domains/Workspaces/Support/WorkspaceContext.php`
- `app/Domains/Listings/{Http/Controllers/ListingController.php,Http/Controllers/ClientListingController.php,Policies/ListingPolicy.php,Services/ListingLifecycle.php}`
- `app/Domains/Finance/Services/{PaymentRecorder,AllocationService,DepositService,FeeCalculator,PayoutCalculator,OwnerStatementPayload}.php`
- `app/Domains/Leases/Services/{LeaseLifecycle,ContractGenerator,SignatureService}.php`
- `app/Domains/Maintenance/Services/MaintenanceLifecycle.php`
- `app/Domains/Viewings/Services/{ViewingLifecycle,OwnerInsightsQuery}.php`
- `app/Domains/Acquisition/Services/{InquiryLifecycle,ApplicationLifecycle,MatchmakerService}.php`
- `app/Providers/AppServiceProvider.php`, `bootstrap/app.php`, `routes/workspace.php`
- `docs/architecture/COMPLETE_SYSTEM_ARCHITECTURE.md` §6, §13, §15, §16
- `git show 599aef5:docs/decisions/DECISIONS.md` (authoritative decision register copy)
