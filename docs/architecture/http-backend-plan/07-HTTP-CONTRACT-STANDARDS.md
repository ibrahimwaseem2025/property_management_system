# 07 — HTTP CONTRACT STANDARDS

> Shared standards that every W-series domain document (`01`–`05`) and every future
> implementation agent MUST follow. Derived from the one verified reference
> implementation: `app/Domains/Listings/Http/` (commit `e2ad98f`, on `dev`).
> Nothing here is invented: each rule cites the file it copies.

---

## 1. Route naming and URI conventions

| Rule | Evidence |
|---|---|
| Domain routes live in `routes/workspace.php` as a flat list — **no** `prefix()` / `middleware()` / `name()` wrapper in the file; the mount side (`bootstrap/app.php`) supplies `/w/{workspace}`, name prefix `workspace.`, and `auth` + `verified` + `ResolveWorkspace` (multi-tenant) or `auth` + `verified` + `BindDefaultWorkspace` (single-tenant). | `routes/workspace.php` header comment; `bootstrap/app.php` `withRouting(then:)` |
| Group each domain in `Route::middleware('module:<key>')->group(...)`. Module key must exist in `database/seeders/ModuleSeeder.php`. | `routes/workspace.php` equipment/branch/listings blocks; `ModuleSeeder.php` |
| Literal URI segments are registered **before** numeric `{model}` catch-alls (`/export`, `/bulk/*`, `/trash` before `/{id}`). | `routes/workspace.php` equipment + branch + listings blocks |
| Numeric route parameters are constrained with `->whereNumber('param')`. | every `{propertyListing}` route in `routes/workspace.php` |
| Route names: `<resource>.<action>` (`listings.index`, `listings.show`, `listings.history`, `listings.publish`). Portal/client endpoints use `<resource>.client.<action>` (`listings.client.index`, `listings.client.show`). | `routes/workspace.php` listings block |
| Mutating endpoints that can be spammed carry `->middleware('throttle:30,1')`; the authenticated client discovery read carries `throttle:60,1`. | `routes/workspace.php` listings block |
| Read-only helper/JSON endpoints use an explicit suffix (`live-row`, `history`). | `routes/workspace.php` equipment/branches writings; listings `history` |
| Method convention: `GET` list/show/read, `POST` create/action/transition, `PUT` full update, `PATCH` partial/toggle, `DELETE` destroy. | `routes/workspace.php` property/equipment/branch blocks |

**Do not create a REST API for appearance.** The established project architecture is
Inertia pages backed by controllers that return `Inertia::render()` for page routes and
`back()->with('success', ...)` redirects for mutations. JSON endpoints exist only where a
first-class JSON consumer needs them (e.g. `live-row`, `export`, chat search); a domain
JSON endpoint must be justified by a page requirement.

## 2. Controller responsibilities

- One controller per resource lane (staff vs client portal). Mirror
  `Listings\Http\Controllers\ListingController` (staff) and
  `ClientListingController` (authenticated client read).
- Location: `app/Domains/<Domain>/Http/Controllers/<Name>Controller.php`.
- `final class` extending `App\Http\Controllers\Controller`.
- Thin controller: authorization, validation, service call, response shaping. **No
  business logic and no direct status mutations.** Every state change goes through the
  domain lifecycle/service class.
- Workspace comes from the request attribute set by `ResolveWorkspace`:
  `$request->attributes->get('workspace')`; throw `InvalidArgumentException` when absent
  (copy `ListingController::currentTenant()`).
- Use `BroadcastsResourceChanges` and call
  `$this->broadcastResourceChanged('<resource>', '<action>', $id, $workspaceId)` after a
  successful mutation (copy `ListingController`). Resource key is a stable string
  (`listings`), never a model class.
- Return `Inertia::render('Domain/Page', [...])` for page GETs; return
  `back()->with('success', __('...'))` for mutations (copy `ListingController::publish`).

## 3. FormRequest conventions

The reference `ListingController` uses inline `$request->validate()` for small payloads
(one `reason` field). For every domain write operation with more than a trivial payload,
use a FormRequest in `app/Domains/<Domain>/Http/Requests/`:

- `authorize()` returns `true`; authorization stays in the policy + controller
  (`abort_unless` / Gate), never split across two places.
- `rules()` validates shape only: types, `required`/`nullable`, `max`, `in:` enum values
  taken from `App\Domains\<Domain>\Enums\*`, existence checks against the **active
  workspace** (closure rule or `Rule::exists(...)->where('workspace_id', $workspaceId)`
  — see AGENTS.md: `exists:` runs on the default connection, so validate users via a
  closure like `FileItemController::existsFileItemRule`).
- Cross-record business gates stay in the service layer (`ApplicationLifecycle`,
  `LeaseLifecycle`, `MaintenanceLifecycle`, etc.). Never duplicate a service gate in a
  FormRequest.
- Accepted fields must be verified against the model `$fillable` and migrations. Do not
  accept columns that do not exist.

## 4. Policy authorization

- Policies are registered in `AppServiceProvider::boot()` via `Gate::policy(...)`
  (all W1–W5 policies are already registered there).
- **Pattern (Listings):** user holds the Spatie workspace-scoped permission AND the row
  belongs to the actor's workspace AND `BranchAccess::canAccess($user, $branchId, $workspaceId)`
  on staff permission paths. Owner/client `viewOwn` paths are identity-based and bypass
  `BranchAccess`.
- **HTTP status pattern:**
  - Index/list without the required permission → `abort_unless($canView, 403)` (ListingController::index).
  - Show / mutation where the row must not be disclosed → `abort_unless($allowed, 404)`
    (ListingController::show / publish / suspend / withdraw). A foreign-workspace row
    is therefore a 404, never a 403 leak.
- Always pass the resolved tenant explicitly: `new ListingPolicy` methods accept
  `?Workspace $workspace = null` and fall back to `WorkspaceContext`.
- Gate actions named in the policy must be called through the policy class (the
  reference calls `(new ListingPolicy)->publish(...)` directly; `xdebug`/Larastan-safe).
- Four-eyes and self-approval denials live in the **service** (e.g.
  `LeaseLifecycle::approve`, `MaintenanceLifecycle::approveCost`,
  `PayoutCalculator::approve`). The policy adds the permission half.

## 5. Workspace and branch scoping

- Workspace isolation: models use `BelongsToWorkspace` (global scope filters to
  `WorkspaceContext` and stamps `workspace_id` on create). Route-model binding resolves
  under that scope; a route-bound row from another workspace 404s before the controller.
  Controllers must still check the row's `workspace_id` via the policy
  (`belongsToUserWorkspace` backstop) and scope index queries with `whereIn`/filters
  intersected against the user's allow-list.
- Branch isolation: use `BranchAccess` (`app/Domains/Branches/Services/BranchAccess.php`)
  server-side only:
  - `branchIdsFor($user, $workspaceId)` → `null` = unrestricted (super admin or
    workspace `Admin` role), list (possibly empty) = deny-by-default allow-list.
  - `canAccess($user, $branchId, $workspaceId)` on row policies.
  - `scopeVisibleTo($query, $user, $workspaceId)` or an explicit
    `whereIn('<table>.branch_id', $ids)` on staff index queries (copy
    `ListingController::index`).
  - A requested `branch_id` filter is intersected with the allow-list; a foreign branch
    filter returns an empty result, never a leak (copy `ListingController::index`).
- Owner/Client access is identity-based through the workspace-scoped
  `OwnerProfile` / `ClientProfile` rows: query `->where('workspace_id', $row->workspace_id)->where('user_id', $user->id)->whereKey($row->owner_profile_id/client_profile_id)->exists()`
  (copy `ListingPolicy::viewOwn`). Never route portal paths through `BranchAccess`.

## 6. Resource serialization and Inertia response contracts

- No API Resource classes exist for domain HTTP surfaces. The reference builds explicit
  row-shaping methods in the controller (`ListingController::row()/detail()`,
  `ClientListingController::present()`). Keep that convention: explicit arrays, fixed
  keys, eager-loaded `only([...])` relationship subsets.
- Never expose raw model models/serializers that leak hidden or owner identity fields.
  The client discovery payload excludes owner identity, internal notes and publication
  machinery (`ClientListingController::present()`).
- Paginated list props use the exact shape from `ListingController::index`:
  `['data' => [...], 'current_page', 'last_page', 'total', 'per_page']` plus a
  `filters` prop echoing applied filters.
- Eager-load every relation read in the shaper (`->with([...])`); `Model::preventLazyLoading`
  is enabled outside production (`AppServiceProvider::boot`).
- Search uses `ILIKE` on PostgreSQL / `LIKE` on SQLite and escapes `%_\` (copy the
  listings search block). Avoid unbounded `get()` on user-facing lists — paginate.
- Page names follow the existing folder convention: `Listings/Index`, `Listings/Show`,
  `Listings/StatusHistory`, `Listings/ClientIndex`, `Listings/ClientShow`. Proposed
  domain pages follow `<Domain>/<Page>` (see each domain doc).

## 7. JSON response conventions

- Only where required: the flat `{data,current_page,last_page,total,per_page}` pagination
  shape is the project convention; single-row JSON helpers (e.g. `live-row`) return the
  row-shaper array.
- A JSON-only endpoint must set an explicit `Accept: application/json` consumer or be
  documented as returning JSON (export, live-row, discovery). Inertia page routes are not
  JSON API endpoints and must not be documented as REST.
- File downloads use the existing storage/file conventions (`FileItem` download handlers,
  `EntityFileController`, `FileItemPolicy`/owner `canViewFiles`) — never a raw model
  `response()->download` without authorization.

## 8. Error response contracts

| Condition | HTTP result | How it behaves in this codebase |
|---|---|---|
| Validation failure (shape, enum, missing field) | **422** | Laravel FormRequest / `$request->validate()`; Inertia returns to the form with errors; JSON returns `errors` map |
| Service validation failure (business gate raised as `ValidationException::withMessages`) | **422** | Services throw `Illuminate\Validation\ValidationException`; controller lets it bubble (copy Listings: invalid transition caught and re-thrown as `ValidationException::withMessages`) |
| Illegal lifecycle transition (`Invalid<Domain>Transition`) | **422** | Controller catches the typed exception and converts it to `ValidationException::withMessages([...])` (copy `ListingController::runTransition`) — never a 500 |
| Authorization failure on a row (show/mutation) | **404** | `abort_unless(policy, 404)` (Listings convention) |
| Missing staff list permission | **403** | `abort_unless($user->can(...), 403)` on index |
| Unauthenticated | redirect to login (Inertia/web) or **401** for JSON requests | Fortify/web middleware; platform `withExceptions` returns JSON for `expectsJson()` |
| Foreign workspace row | **404** | `BelongsToWorkspace` scope + policy workspace backstop |
| Cross-branch row (restricted staff) | **404** | policy `BranchAccess::canAccess` + `abort_unless(..., 404)` |
| Missing route param / soft-deleted row | **404** | route model binding under workspace scope |
| Module disabled for the active workspace | **404** | `EnsureModuleEnabled` (`abort_unless($registry->moduleEnabled(...), 404)`) |
| Unknown/failed server error | **500** with Inertia error page; stack traces only outside local/testing | `bootstrap/app.php` `withExceptions` |

Never expose stack traces, SQL messages or internal class names in a user-facing error.
Service messages are safe to surface (they are domain sentences).

## 9. Lifecycle exception handling

- Every domain has one typed exception class:
  `Acquisition\Exceptions\{InvalidInquiryTransition, InvalidApplicationTransition, MatchmakerBlocked}`,
  `Viewings\Exceptions\InvalidViewingTransition`,
  `Leases\Exceptions\InvalidLeaseTransition`,
  `Maintenance\Exceptions\{InvalidMaintenanceTransition, MaintenanceCostApprovalDenied, MaintenanceNotReportable, MaintenanceReporterNotAllowed}`,
  `Listings\Exceptions\InvalidListingTransition`.
  Finance services raise `ValidationException` (and `AuthorizationException` for BR-76).
- Controllers must catch the typed transition exception and map it to a 422 field error
  (copy `ListingController::runTransition`). Services are the only writers of status
  columns; controllers never assign `status`.
- State machines are authoritative as implemented in the enum maps / service methods
  (documented per domain in `01`–`05`).

## 10. Transaction boundaries and idempotency

- Multi-row writes live inside `DB::transaction()` in the service (verified across
  `ApplicationLifecycle`, `ViewingLifecycle`, `LeaseLifecycle`, `PaymentRecorder`,
  `AllocationService`, `DepositService`, `PayoutCalculator`, `MaintenanceLifecycle`).
  Controllers do **not** wrap service calls in their own transaction unless the controller
  performs a second write that must be atomic with it (none currently do).
- Row locks (`lockForUpdate()`) are used for money (`AllocationService`, `DepositService`)
  and conditional status claims (`MaintenanceLifecycle::transition` uses a conditional
  `UPDATE ... WHERE status = <from>`).
- Duplicate protection already implemented: BR-33 partial unique on open applications,
  BR-54 one-live-lease-per-unit, unique receipt/reference sequences (`ReferenceAllocator`),
  `payments_external_reference_dedup`, one-active fee per lease-period, one-live payout per
  lease-period, `renewal_reminder_sent_at` dedup, `maintenance_costs` immutability.
- Controllers must not add a second write path around these invariants; idempotency is
  enforced by the service and DB constraints. Where a mutation can be replayed by a
  double-submit, the service's existing guard (conditional claim / unique index / status
  check) is the protection and must be tested at HTTP level.

## 11. Privacy and redaction

- Owner-facing surfaces receive **only** anonymised payloads:
  - `OwnerInsightsQuery::forOwner()` returns exactly
    `total_viewings_completed`, `reason_responses`, `min_responses`,
    `percentages_disclosed`, `reason_percentages`, `timeline` where each timeline entry is
    exactly `{date, interested, owner_summary}`. Raw `comments`, client names and profile
    ids never appear.
  - `OwnerStatementPayload::for()` returns `payout`, `property`, `tenant.label = 'Tenant (anonymised)'`,
    `statement` (`lines`, `generated_for`, `html`); no tenant names.
- BR-15: matching uses only `ClientPreference::matchingCriteria()` — never sex or date of
  birth. Do not add demographic fields to match payloads.
- BR-82: portal maintenance payloads must use `MaintenanceRequest::updatesFor('public')`
  (visibility-filtered) and respect `is_owner_visible` / `is_client_visible`; internal
  updates never reach owner/client payloads.
- Every controller shaping an owner/client payload must have a payload-key test
  (copy `tests/Feature/Viewings/OwnerInsightsQueryTest.php`).

## 12. Pest v4 testing conventions

- Add `tests/Feature/<Domain>/<Feature>HttpTest.php` per domain (mirror
  `tests/Feature/Listings/ListingHttpTest.php`). Existing domain tests are service-level
  and policy-level; do not rename or delete them.
- Required coverage for every endpoint group:
  1. success path + exact status + Inertia component/props (or JSON shape);
  2. database state after the write (status, history row, side effects);
  3. invalid payload → 422 with the expected error key;
  4. illegal lifecycle transition → 422 (never 500);
  5. unauthenticated → redirect/401;
  6. authenticated without permission → 403 (index) / 404 (row);
  7. cross-workspace row → 404 (foreign workspace);
  8. cross-branch row → 404 for restricted staff, allowed for unrestricted admin
     (`BranchAccess` test pattern: `ListingHttpTest.php` "scopes the staff index to the
     assigned branches…" and "404s a cross-branch listing for restricted staff…");
  9. ownership/self-service violations → 404/403;
  10. four-eyes denial (self-approval) → 422;
  11. privacy/anonymization payload keys (no raw client data);
  12. duplicate/replay protection where the domain has one.
- Tests must verify HTTP behaviour + DB state + side effects, not only assert 200.
- Use `postJson` for JSON validation tests (AGENTS.md testing gotcha).
- Reset/restore `WorkspaceContext` and set Spatie team id via the same helpers the
  existing tests use (see `ListingHttpTest.php` setup).
- Run `vendor/bin/pint --dirty` after PHP edits and the targeted Pest file(s). Full
  `make test-all` only when the project instructions require it.

## 13. Readiness gate for a domain

A domain may be marked **HTTP-complete** only when all of the following hold:

1. Every required operation has a verified route in `routes/workspace.php` under the
   correct `module:<key>` middleware.
2. Controllers delegate every business rule to the existing domain service.
3. FormRequests (or inline validation for trivial payloads) enforce the input contract.
4. Policies enforce workspace, branch (`BranchAccess`) and ownership boundaries; denied
   rows return 404; missing list permission returns 403.
5. Response shapes match the documented contracts and exclude private fields.
6. Services keep transactions/locks/append-only protections; no new write path bypasses
   them.
7. Anonymized surfaces (owner insights, owner statements, maintenance visibility) leak no
   identity or internal comment.
8. Broadcast/`ResourceChanged` is dispatched from every mutation that changes a list.
9. Pest HTTP tests from the domain matrix pass.
10. No frontend/Vue/TS file was modified by the backend task.
