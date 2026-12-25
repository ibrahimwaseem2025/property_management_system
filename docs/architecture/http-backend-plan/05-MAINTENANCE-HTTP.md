# 05 — MAINTENANCE HTTP (W5)

> Scope: `maintenance_requests`, `maintenance_updates`, `maintenance_costs`,
> `maintenance_status_history`, `MaintenanceLifecycle`.
> **No `app/Domains/Maintenance/Http/` directory or maintenance route exists today.**
> Every route in §B is `PROPOSED`.
> Module gate: `module:maintenance` (module row seeded by `ModuleSeeder.php`).

---

## A. Existing implementation inventory

### Models
| File | Notes |
|---|---|
| `app/Domains/Maintenance/Models/MaintenanceRequest.php` | `maintenance_requests`; implements `FileOwner` (report photos ride files). Fillable: `workspace_id, branch_id, property_id, lease_id, reported_by_user_id, category, priority, title, description, is_owner_visible, is_client_visible`. `status`, `assigned_to_user_id`, timestamps (`triaged_at`, `resolved_at`, `closed_at`), `resolution_notes` are written by the lifecycle, not fillable. Casts: `category` → `MaintenanceCategory`, `priority` → `MaintenancePriority`, `status` → `MaintenanceStatus`, booleans. Relations: `property`, `branch`, `lease`, `reporter`, `assignee`, `updates`, `statusHistory`, `costs`. `updatesFor(string $audience)` — `staff` gets all updates, `owner`/`client` get `public` only, and returns empty collection when the matching visibility flag is false. `isPortalParty(User)` — reporter, active-lease client, or current owner (property ownership `valid_until IS NULL` with matching `ownerProfile.user_id`). `canManageFiles` (`manage all files` or `manage maintenance`); `canViewFiles` (manage/view maintenance or portal party). |
| `app/Domains/Maintenance/Models/MaintenanceUpdate.php` | `maintenance_updates`; `UPDATED_AT = null` (append-only); fillable: `workspace_id, maintenance_request_id, author_user_id, visibility, from_status, to_status, body`. Casts: `visibility` → `MaintenanceUpdateVisibility` (`public, internal`). `scopeVisibleTo($query, string $audience)` — `staff` returns all, other audiences filter `visibility = public`. |
| `app/Domains/Maintenance/Models/MaintenanceCost.php` | `maintenance_costs`; fillable: `workspace_id, maintenance_request_id, recorded_by_user_id, amount, description, vendor, reference`. Approval fields (`approved_by_user_id`, `approved_at`) set by lifecycle; approved rows are immutable (model refuses update/delete — verified by tests "makes approved costs immutable — no update and no delete path"). |
| `app/Domains/Maintenance/Models/MaintenanceStatusHistory.php` | append-only (`UPDATED_AT = null`); `request`, `changedBy`. |

### Services and exact signatures
`app/Domains/Maintenance/Services/MaintenanceLifecycle.php`:
- `submit(Property $property, User $reporter, array $attrs): MaintenanceRequest` — `$attrs`: `category` (required, `MaintenanceCategory`), `priority` (default `normal`, `MaintenancePriority`), `title` (required), `description` (required). Resolves reporter role (client with active lease → owner with current ownership → staff) — BR-80; branch derived from the property — BR-81; notifies branch staff + owner excluding reporter (BR-81/FR-38); writes initial history row. Throws `ValidationException` on bad category/priority/empty title/description; `MaintenanceNotReportable`/`MaintenanceReporterNotAllowed` for disallowed reporters.
- `triage(MaintenanceRequest, User $actor, ?string $note = null): MaintenanceRequest` — conditional transition; optional public note.
- `assign(MaintenanceRequest, User $actor, User $assignee, ?string $note = null): MaintenanceRequest` — staff actor only (`assertStaffActor`), assignee must be workspace staff, optional public note.
- `progress(MaintenanceRequest, User $actor, string $body, string $visibility = 'public'): MaintenanceRequest` — assigned → in_progress on first progress note; notes append while in_progress; `visibility` in `MaintenanceUpdateVisibility`; **service does not check staff actor — HTTP must gate it with `manage maintenance`.**
- `resolve(MaintenanceRequest, User $actor, string $resolutionNotes, ?string $body = null): MaintenanceRequest` — mandatory resolution notes; optional public body.
- `reopen(MaintenanceRequest, User $actor, string $body): MaintenanceRequest` — resolved → in_progress; body required; public update.
- `close(MaintenanceRequest, User $actor): MaintenanceRequest` — resolved → closed; **allows reporter or staff** (`MaintenanceNotReportable` otherwise).
- `cancel(MaintenanceRequest, User $actor, string $reason): MaintenanceRequest` — submitted/triaged only; reason required; writes internal update.
- `setPortalVisibility(MaintenanceRequest, User $actor, bool $ownerVisible, bool $clientVisible): MaintenanceRequest` — staff only (`assertStaffActor`).
- `recordCost(MaintenanceRequest, User $actor, array $attrs): MaintenanceCost` — `$attrs`: `amount` (> 0), `description` (required), `vendor`, `reference`. Correctable before approval.
- `approveCost(MaintenanceCost $cost, User $actor): MaintenanceCost` — **four-eyes:** refuses self-approval (`MaintenanceCostApprovalDenied`), already-approved (`MaintenanceCostApprovalDenied`), stamps `approved_by_user_id`/`approved_at`; approved rows immutable.

### Enums
- `MaintenanceStatus`: `submitted, triaged, assigned, in_progress, resolved, closed, cancelled`; `exits()` — `submitted → triaged|cancelled`; `triaged → assigned|cancelled`; `assigned → in_progress`; `in_progress → resolved`; `resolved → closed|in_progress` (reopen); `closed|cancelled` terminal.
- `MaintenanceCategory`: `plumbing, electrical, appliance, structural, furniture, other`.
- `MaintenancePriority`: `low, normal, high, urgent`.
- `MaintenanceUpdateVisibility`: `public, internal`.

### Exceptions
`InvalidMaintenanceTransition`, `MaintenanceCostApprovalDenied`, `MaintenanceNotReportable`, `MaintenanceReporterNotAllowed`.

### Policies (registered in `AppServiceProvider`)
- `MaintenanceRequestPolicy`: `view` (`view maintenance` + workspace; super admin bypass), `manage` (`manage maintenance` + workspace), `viewOwn` (identity `isPortalParty`; no permission — BR-80). **No `BranchAccess` wiring.**
- `MaintenanceCostPolicy`: `record` (`record maintenance costs` + workspace), `approve` (same permission; four-eyes in service). **No `BranchAccess` wiring.**
- `MaintenanceRequest::canViewFiles`/`canManageFiles` for the file tree (photos).

### Migrations (verified columns)
- `2026_07_15_000000_create_maintenance_requests_table.php`: `workspace_id, branch_id, property_id, lease_id, reported_by_user_id, category, priority, title, description, status, assigned_to_user_id, triaged_at, resolved_at, closed_at, resolution_notes, is_owner_visible, is_client_visible` (+ index on `status`).
- `2026_07_15_000100_create_maintenance_status_history_table.php`.
- `2026_07_15_000200_create_maintenance_updates_table.php`: `workspace_id, maintenance_request_id, author_user_id, visibility, from_status, to_status, body, created_at`.
- `2026_07_15_000300_create_maintenance_costs_table.php`: `workspace_id, maintenance_request_id, recorded_by_user_id, amount, description, vendor, reference, approved_by_user_id, approved_at`.
- `2026_07_15_000400_add_business_context_to_conversations_table.php` (chat context for mediated threads).
- `2026_07_15_000500_create_notification_delivery_logs_table.php` (delivery logging).

### Existing tests (service/policy level — **no HTTP tests**)
- `tests/Feature/Maintenance/MaintenanceLifecycleTest.php` (225)
- `tests/Feature/Maintenance/MaintenanceAuthorizationTest.php` (115)
- `tests/Feature/Maintenance/MaintenanceCostTest.php` (110)
- `tests/Feature/Maintenance/MaintenanceVisibilityTest.php` (91)

### Existing operations vs gaps
**Existing:** submit (BR-80/81 reporter validation, branch derivation, notification), triage/assign/progress/resolve/reopen/close/cancel with conditional-claim transitions and history, portal visibility flags, BR-82 update visibility filtering, cost record/approve with four-eyes and immutability, file tree permissions.
**Missing:**
1. HTTP layer (controllers/routes/FormRequests/Inertia pages/tests).
2. `BranchAccess` in the two policies + branch-scoped staff index.
3. **Owner "add notes and request escalation"** — no service path for owners to post updates or escalate; service `progress` is an operational lane with no staff assertion (so HTTP must not expose it to portals). Mark **BLOCKED / not designed**.
4. **Owner cost approval / acknowledge major costs** — explicitly descoped (`DECISIONS.md` §3 descope list: "owner cost-approval"; UD-19). Mark descoped in `06`.
5. **Contractor assignment** — descoped (no contractor model); `assign` only accepts workspace staff (`isStaffUser`). Page/story mention contractors → descoped.
6. Owner/client "reopen" and "confirm resolution/close" have service support (`reopen`, `close`) but no portal policy action beyond `viewOwn`; HTTP portal close/reopen requires identity check (reporter/party) + service's own checks. `close` already allows reporter; `reopen` does not check actor role — the controller must restrict portal reopen to the reporter/portal party and staff to `manage maintenance`. Flag the missing actor check in `reopen` as an **OPEN verification item** (do not modify the service unless the task explicitly allows it; if the implementation needs it, report the gap).

---

## B. HTTP route contract

Mounted in `routes/workspace.php` inside `Route::middleware('module:maintenance')->group(...)`. All PROPOSED. Portal routes are identity-based (`viewOwn`).

### Staff routes (`Maintenance\Http\Controllers\MaintenanceRequestController`, `MaintenanceCostController`)

| Method | URI | Route name | Middleware | Module gate | Role/permission gate | Status |
|---|---|---|---|---|---|---|
| GET | `/maintenance-requests` | `maintenance.index` | — | `module:maintenance` | `view maintenance`; branch-scoped (UD-01) | PROPOSED |
| GET | `/maintenance-requests/{maintenanceRequest}` | `maintenance.show` | — | `module:maintenance` | `view maintenance` + branch | PROPOSED |
| POST | `/maintenance-requests` | `maintenance.store` | `throttle:30,1` | `module:maintenance` | Authenticated workspace member; service resolves reporter role (client with active lease / current owner / staff) — BR-80; branch derived from property — BR-81 | PROPOSED |
| POST | `/maintenance-requests/{maintenanceRequest}/triage` | `maintenance.triage` | `throttle:30,1` | `module:maintenance` | `manage maintenance` + branch | PROPOSED |
| POST | `/maintenance-requests/{maintenanceRequest}/assign` | `maintenance.assign` | `throttle:30,1` | `module:maintenance` | `manage maintenance` + branch; assignee workspace staff | PROPOSED |
| POST | `/maintenance-requests/{maintenanceRequest}/progress` | `maintenance.progress` | `throttle:30,1` | `module:maintenance` | `manage maintenance` + branch; `body` required, `visibility` in `public\|internal` | PROPOSED |
| POST | `/maintenance-requests/{maintenanceRequest}/resolve` | `maintenance.resolve` | `throttle:30,1` | `module:maintenance` | `manage maintenance` + branch; `resolution_notes` required | PROPOSED |
| POST | `/maintenance-requests/{maintenanceRequest}/reopen` | `maintenance.reopen` | `throttle:30,1` | `module:maintenance` | `manage maintenance` + branch; `body` required | PROPOSED |
| POST | `/maintenance-requests/{maintenanceRequest}/close` | `maintenance.close` | `throttle:30,1` | `module:maintenance` | `manage maintenance` + branch (staff close path) | PROPOSED |
| POST | `/maintenance-requests/{maintenanceRequest}/cancel` | `maintenance.cancel` | `throttle:30,1` | `module:maintenance` | `manage maintenance` + branch; `reason` required | PROPOSED |
| POST | `/maintenance-requests/{maintenanceRequest}/visibility` | `maintenance.visibility` | `throttle:30,1` | `module:maintenance` | `manage maintenance` + branch; `is_owner_visible`, `is_client_visible` booleans | PROPOSED |
| POST | `/maintenance-requests/{maintenanceRequest}/costs` | `maintenance.costs.store` | `throttle:30,1` | `module:maintenance` | `record maintenance costs` + branch | PROPOSED |
| POST | `/maintenance-costs/{maintenanceCost}/approve` | `maintenance.costs.approve` | `throttle:30,1` | `module:maintenance` | `record maintenance costs` + branch; four-eyes in service (self-approval → 422) | PROPOSED |

### Portal routes (`Maintenance\Http\Controllers\ClientMaintenanceController`)

| Method | URI | Route name | Middleware | Module gate | Role/permission gate | Status |
|---|---|---|---|---|---|---|
| GET | `/my/maintenance-requests` | `maintenance.client.index` | — | `module:maintenance` | Identity: own requests where `isPortalParty($user)`; audience-filtered updates; respects owner/client visibility flags | PROPOSED |
| GET | `/my/maintenance-requests/{maintenanceRequest}` | `maintenance.client.show` | — | `module:maintenance` | `MaintenanceRequestPolicy::viewOwn` (404 otherwise); updates via `updatesFor($audience)` where audience = `owner` or `client` | PROPOSED |
| POST | `/my/maintenance-requests` | `maintenance.client.store` | `throttle:30,1` | `module:maintenance` | Identity-based report on own property/lease (service BR-80/81 gates); payload `property_id` in body | PROPOSED |
| POST | `/my/maintenance-requests/{maintenanceRequest}/close` | `maintenance.client.close` | `throttle:30,1` | `module:maintenance` | `viewOwn`; service `close` additionally requires reporter or staff (`MaintenanceNotReportable` → 422/403) | PROPOSED |
| POST | `/my/maintenance-requests/{maintenanceRequest}/reopen` | `maintenance.client.reopen` | `throttle:30,1` | `module:maintenance` | `viewOwn`; **service does not assert actor role — verify/restrict to reporter/portal party before exposing; OPEN** | PROPOSED (with caveat) |

**NOT REQUIRED / BLOCKED / DESCOPED:**
- Owner note/escalation route — no service; BLOCKED.
- Owner cost approval/acknowledgement — descoped (`DECISIONS.md` §3).
- Contractor assignment — descoped (no contractor model; `assign` accepts staff only).
- Direct progress updates from portals — not exposed; operational updates are staff-only.

---

## C. Controller architecture

| Controller | Responsibility |
|---|---|
| `MaintenanceRequestController` | Staff request list/show, submit, triage/assign/progress/resolve/reopen/close/cancel, portal visibility toggle. |
| `MaintenanceCostController` | Staff record cost + approve cost (reuses `MaintenanceLifecycle::recordCost`/`approveCost`). |
| `ClientMaintenanceController` | Portal own-request list/show/submit/close/reopen (identity-based `viewOwn` + audience-filtered payloads). |

Rules:
- Every mutation goes through `MaintenanceLifecycle`; controllers never write `status`, `assigned_to_user_id`, `resolution_notes` or approval stamps directly.
- Map `InvalidMaintenanceTransition`, `MaintenanceCostApprovalDenied`, `MaintenanceNotReportable`, `MaintenanceReporterNotAllowed` to 422 `ValidationException` field errors (copy `ListingController::runTransition`) — never a 500. (Alternatively `MaintenanceReporterNotAllowed` is an authorization-style denial; map it to 422 on submit per service-thrown `ValidationException`/typed exception, or 403 if the controller's policy already denied — decide consistently and test.) `AuthorizationException` stays 403.
- Staff `progress` is gated by `manage maintenance` in the controller/policy (service does not check).
- Portal payloads: determine audience from actor role (`owner` if current ownership, `client` if active-lease client) and call `updatesFor($audience)`; never include internal updates, costs, assignee internals or staff-only notes. Portal list/show must filter out requests whose role flag is false (or return empty updates per `updatesFor`; the payload must never leak internal updates).
- Portal `reopen`: verify the actor is the reporter or portal party; do not let a random party reopen; document the service's missing actor check in the report.
- Broadcasts: `broadcastResourceChanged('maintenance', '<action>', $request->id, $request->workspace_id)` after list-visible mutations.
- Branch scoping: after `BranchAccess` wiring, scope staff index by `branch_id`; property-based submit derives branch server-side.
- Pagination + filters (existing columns only): `status`, `priority`, `category`, `branch_id`, `property_id`, `assigned_to_user_id`, `q` (title), date range (`created_at`).

## D. FormRequest contracts

Location `app/Domains/Maintenance/Http/Requests/`.

| FormRequest | Fields (bold required) | Rules |
|---|---|---|
| `StoreMaintenanceRequest` | **`property_id`**, **`category`**, **`title`**, **`description`**, `priority` nullable | `property_id` workspace property; `category` in `MaintenanceCategory`; `priority` in `MaintenancePriority` (default `normal`); title/description string (service enforces non-empty). Reporter/client/owner/staff eligibility and branch derivation stay in `MaintenanceLifecycle::submit` |
| `TriageRequest` | `note` nullable | string max 1000 |
| `AssignMaintenanceRequest` | **`assignee_user_id`** | workspace staff user (closure rule; service also checks `isStaffUser`); `note` nullable string max 1000 |
| `ProgressUpdateRequest` | **`body`**, `visibility` nullable | `visibility` in `MaintenanceUpdateVisibility` (default `public`); body non-empty (service) |
| `ResolveMaintenanceRequest` | **`resolution_notes`**, `body` nullable | strings; service requires non-empty notes |
| `ReopenMaintenanceRequest` | **`body`** | string; non-empty |
| `CancelMaintenanceRequest` | **`reason`** | string max 500 |
| `SetPortalVisibilityRequest` | **`is_owner_visible`**, **`is_client_visible`** | booleans |
| `RecordMaintenanceCostRequest` | **`amount`**, **`description`**, `vendor` nullable, `reference` nullable | `amount` numeric > 0 (DB CHECK + service); description non-empty |
| Client submit | reuses `StoreMaintenanceRequest` | same fields; reporter resolved server-side |

Service-owned business rules: reporter eligibility (client active lease / current owner / staff), branch derivation (BR-81), ST-07 transition map, staff-only assign/visibility, conditional status claims, resolution-notes requirement, cost positive amount, self-approval denial, approved-cost immutability, notification recipients.

## E. Policy and authorization matrix

| Operation | System Admin | Branch Manager | Property Specialist (`Staff`) | Receptionist | Property Owner | Client |
|---|---|---|---|---|---|---|
| Staff request list/show | ✅ | ✅ `view maintenance` | ✅ `view maintenance` | ✅ `view maintenance` (read-only) | ⛔ | ⛔ |
| Triage/assign/progress/resolve/reopen/close/cancel (staff) | ✅ | ✅ `manage maintenance` | ✅ `manage maintenance` | ⛔ (no `manage maintenance`) | ⛔ | ⛔ |
| Set portal visibility | ✅ | ✅ `manage maintenance` | ✅ `manage maintenance` | ⛔ | ⛔ | ⛔ |
| Record cost / approve cost | ✅ | ✅ `record maintenance costs` | ✅ `record maintenance costs` (four-eyes service) | ⛔ | ⛔ | ⛔ |
| Portal submit on own property/lease | — | — | — | — | 🔑 current owner (service BR-80) | 🔑 active-lease client (service BR-80) |
| Portal list/show own requests | — | — | — | — | 🔑 `viewOwn` + audience filter | 🔑 `viewOwn` + audience filter |
| Portal close | — | — | — | — | 🔑 reporter (service check) | 🔑 reporter (service check) |
| Portal reopen | — | — | — | — | 🔑 reporter/portal party (**verify service actor check**) | 🔑 reporter/portal party (**verify**) |

Constraints:
- **Branch isolation (prerequisite):** add `BranchAccess::canAccess($user, $request->branch_id, $workspaceId)` to `MaintenanceRequestPolicy::view/manage` and `MaintenanceCostPolicy::record/approve`; branch-scoped staff index. Portal `viewOwn` untouched and never routed through `BranchAccess`.
- **Workspace isolation:** policy workspace check (currently `sameWorkspace` via `WorkspaceContext`); foreign workspace → 404.
- **Receptionist:** read-only (`view maintenance`); denied manage/costs.
- **BR-82 privacy:** portal payloads use `updatesFor('owner'|'client')` and never expose internal updates, costs, vendor details or staff-only notes. Staff see all updates (`updatesFor('staff')`).
- **BR-80 identity:** portal requests anchor through the request's own property/lease ownership; no permission required. Do not accept `reported_by_user_id` from a client payload.
- **UD-06 four-eyes:** `approveCost` refuses self-approval; Staff/BM both hold `record maintenance costs`, so the service rule is the gate. Test both self-approval denial and different-staff approval.
- **Notifications:** submit fires `MaintenanceSubmittedNotification` to branch staff + owner excluding reporter (already implemented); HTTP must not duplicate notifications.

## F. Request, response and Inertia contracts

| Page | Component | Props |
|---|---|---|
| Staff request list | `Maintenance/Index` | `requests: {data: RequestRow[], ...pagination}`, `filters: {status, priority, category, branch_id, property_id, assigned_to_user_id, q}`, `visible_branches`, `can_manage`, `can_record_costs` |
| Staff request detail | `Maintenance/Show` | `request: RequestDetail`, `updates: [UpdateRow]` (all visibilities), `costs: [CostRow]`, `status_history`, `can_manage`, `can_record_costs`, `can_approve_cost` flags |
| Portal request list | `Maintenance/ClientIndex` | `requests: {data: ClientRequestRow[], ...pagination}` (own only) |
| Portal request detail | `Maintenance/ClientShow` | `request: ClientRequestDetail`, `updates: [ClientUpdateRow]` (public only, audience-filtered) — no costs, no internal updates |

Proposed shapers:
- `RequestRow` (staff): `id, branch: {id, name}, property: {id, property_code, name}, lease: {id, lease_reference} | null, reported_by: {id, first_name, last_name}, category, priority, status, title, description, assigned_to: {id, first_name, last_name} | null, is_owner_visible, is_client_visible, triaged_at, resolved_at, closed_at, created_at`.
- `RequestDetail` (staff): row + `resolution_notes`, `updates: [{id, author_user_id, visibility, from_status, to_status, body, created_at}]`, `costs: [{id, amount, description, vendor, reference, recorded_by_user_id, approved_by_user_id, approved_at}]`, `status_history: [{id, old_status, new_status, changed_by_user_id, reason, created_at}]`.
- `ClientRequestRow` (portal): `id, property: {id, property_code, name}, category, priority, status, title, description, created_at, resolved_at, closed_at` — **exclude** assignee identity unless the product wants it, internal `is_*_visible` flags, costs.
- `ClientRequestDetail`: row + `resolution_notes` (if resolved/closed), `updates: [{id, body, from_status, to_status, created_at}]` (no author identity if internal, no visibility field? — include only public updates; do not expose internal update rows), `status_history` summary if allowed. No `costs`.
- `UpdateRow` (staff): includes `visibility`; `ClientUpdateRow`: public only.

**Nonexistent fields flagged:** no `maintenance_requests.priority` DB enum CHECK except string + casts (the CHECK exists per architecture summary — verify column; no `cost` total column on the request), no `maintenance_requests.contractor_*`, no `maintenance_requests.escalated_at`, no `resolution_notes` exposed on portal detail until resolved/closed per shaping rule, no `maintenance_costs.status` column (approval is `approved_by_user_id`/`approved_at`).

## G. Pest v4 feature test matrix

Existing tests (keep): 4 files in §A (33 `it()` cases). **Proposed** `tests/Feature/Maintenance/MaintenanceHttpTest.php`:

| Area | Proposed tests |
|---|---|
| Staff index/show | guest redirect; user without `view maintenance` → 403; Receptionist/Staff/BM/Admin read; branch-scoped index; foreign workspace 404; cross-branch 404 for restricted staff, allowed for unrestricted admin; filters status/priority/category/branch/property; pagination shape |
| Submit | client with active lease submits → `submitted` + history + branch derived from property + notification (faked); owner with current ownership submits; staff submits on behalf; portal user with no relationship → 403/422 (service `MaintenanceNotReportable`/`MaintenanceReporterNotAllowed` mapped); invalid category/priority → 422; missing title/description → 422; foreign property → 422/404 |
| Lifecycle | triage/assign/progress/resolve/close happy path with history; illegal transitions → 422 not 500; Receptionist denied triage/assign/progress/resolve/cancel/visibility → 404/403; assign to non-staff → 422; progress visibility `internal` hidden from portal payload; cancel from submitted/triaged only, reason required; close by non-reporter non-staff → 422/403 |
| Visibility (BR-82) | staff sees internal updates; portal owner/client payload contains only public updates; `is_owner_visible=false` empties owner updates / hides; `is_client_visible=false` empties client updates / hides; portal cannot flip visibility (403/404); setPortalVisibility by staff works |
| Costs | record cost by `record maintenance costs` staff → row; amount ≤ 0 → 422; approve by different staff → stamp; self-approval by recorder → 422; approve already approved → 422; approved cost cannot be mutated via HTTP (no update route); Receptionist denied; cross-branch denied |
| Portal actions | own request list/show; other party's request 404; portal close by reporter allowed (service check); portal close by non-reporter denied; portal reopen restricted per verified actor check (test reporter; if service lacks check, document and enforce controller check) |
| Privacy/regression | portal payload excludes costs/internal updates/assignee internals; existing 33 tests unchanged; broadcasts dispatched |

## H. Dependencies and implementation order

**Prerequisites:** `00` §13 row W5 — `BranchAccess` in `MaintenanceRequestPolicy`/`MaintenanceCostPolicy` + branch-scoped staff index; verify `reopen` actor restriction before exposing the portal reopen route; routes under `module:maintenance`. **Blocked:** owner note/escalation; owner cost approval is descoped; contractor assignment descoped.

**Service methods:** §A. **Policies to update:** `MaintenanceRequestPolicy`, `MaintenanceCostPolicy` (branch on staff paths only). **Other domain dependencies:** `Property` (property/ownership lookup), `Leases` (active lease context), `Profiles` (`OwnerProfile`/`ClientProfile` identity via `isPortalParty`), `Files` (report photo tree), `Chat` (mediated conversation context, gated by `CHAT_ENABLED`), `Notifications` (submission notification). **External blockers:** SMS UD-11 unrelated.

**Implementation order:**
1. `BranchAccess` wiring in the two policies + branch-scoped index; verify `reopen` actor check.
2. `MaintenanceRequestController` staff index/show/submit/triage/assign/progress/resolve/reopen/close/cancel/visibility + routes/requests/tests.
3. `MaintenanceCostController` record/approve + tests (four-eyes + immutability).
4. `ClientMaintenanceController` portal list/show/submit/close/reopen with audience-filtered payloads + privacy tests.
5. Broadcasts, `pint --dirty`, targeted Pest run.

## I. Z.ai Single-Domain Execution Brief (W5)

```text
You are implementing the W5 MAINTENANCE HTTP surface for Housing_4_Raajje (Laravel 13, Pest 4).

Read first:
- docs/architecture/http-backend-plan/00-PREREQUISITES-AND-GATES.md
- docs/architecture/http-backend-plan/07-HTTP-CONTRACT-STANDARDS.md
- docs/architecture/http-backend-plan/05-MAINTENANCE-HTTP.md (this plan)
- Reference: app/Domains/Listings/Http/Controllers/ListingController.php,
  app/Domains/Listings/Policies/ListingPolicy.php, routes/workspace.php,
  tests/Feature/Listings/ListingHttpTest.php

Scope — implement ONLY the Maintenance HTTP layer described in 05-MAINTENANCE-HTTP.md:
1. Wire BranchAccess into MaintenanceRequestPolicy (view/manage staff paths) and
   MaintenanceCostPolicy (record/approve) and scope the staff index to branch. Keep
   viewOwn identity-based and untouched.
2. Add FormRequests under app/Domains/Maintenance/Http/Requests/ per §D.
3. Add MaintenanceRequestController, MaintenanceCostController and
   ClientMaintenanceController under app/Domains/Maintenance/Http/Controllers/. Reuse
   MaintenanceLifecycle for every transition/cost operation; never write status,
   assignee, resolution_notes or approval stamps directly. Map
   InvalidMaintenanceTransition, MaintenanceCostApprovalDenied,
   MaintenanceNotReportable and MaintenanceReporterNotAllowed to 422 ValidationException
   where they are business-rule failures (never 500). Dispatch
   broadcastResourceChanged on mutations.
4. Register the PROPOSED routes in routes/workspace.php inside
   Route::middleware('module:maintenance')->group(...) with the exact names, methods,
   whereNumber constraints and throttles from §B. Gate staff progress with
   manage maintenance (the service does not assert staff). Before exposing the portal
   reopen route, verify whether MaintenanceLifecycle::reopen restricts the actor; if it
   does not, enforce reporter/portal-party restriction in the controller and report the
   service gap.
5. Implement Inertia responses with the component names and prop shapes in §F. Portal
   payloads must use updatesFor('owner'|'client') (public-only updates, empty when the
   role flag is false) and must never include internal updates, costs, vendor data or
   staff-only notes. Staff see all updates. Do not accept reported_by_user_id from a
   portal payload.
6. Add Pest v4 HTTP tests (tests/Feature/Maintenance/MaintenanceHttpTest.php) covering
   §G. Keep all existing Maintenance tests passing.

Constraints:
- Do not add a module row, permissions or contractor/escalation models. Do not modify
  frontend files. Owner cost approval and contractor assignment are descoped.
- Never invent fields/enums/service methods. If a needed service method is missing, stop
  and report it instead of writing business logic in a controller.
- Run `docker compose exec app vendor/bin/pint --dirty` and
  `docker compose exec app php artisan test tests/Feature/Maintenance`.

Finish with a report listing files changed/created, routes added, tests run with
pass/fail counts, blocked/open items (owner notes/escalation, reopen actor check), and
confirmation that no out-of-scope files were modified.
```
