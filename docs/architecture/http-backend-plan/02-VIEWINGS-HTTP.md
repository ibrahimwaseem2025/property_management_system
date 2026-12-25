# 02 — VIEWINGS HTTP (W2)

> Scope: `viewings`, `viewing_feedback`, `viewing_feedback_categories`, `viewing_feedback_reasons`, `OwnerInsightsQuery`.
> **No `app/Domains/Viewings/Http/` directory or viewing route exists today.**
> Every route in §B is `PROPOSED`.
> Module gate: **`module:acquisition`** — there is no `viewings` module row
> (`database/seeders/ModuleSeeder.php`; `tests/Feature/Viewings/ViewingSeederTest.php`:
> "seeds the two viewing permissions without a separate module row").

---

## A. Existing implementation inventory

### Models
| File | Notes |
|---|---|
| `app/Domains/Viewings/Models/Viewing.php` | `viewings`; fillable: `workspace_id, listing_id, property_id, property_unit_id, client_profile_id, branch_id, staff_user_id, inquiry_id, viewing_reference, scheduled_at, staff_notes, cancellation_reason`. Casts: `scheduled_at`, `completed_at` datetime, `status` → `ViewingStatus`. Relations: `listing`, `property`, `unit`, `clientProfile`, `branch`, `staff`, `inquiry`, `feedback` (hasOne), `statusHistory`. Scopes: `open`, `status`; `canTransitionTo`/`assertTransitionTo`. |
| `app/Domains/Viewings/Models/ViewingFeedback.php` | `viewing_feedback`; fillable: `workspace_id, viewing_id, interested, sentiment, comments, owner_summary, submitted_by_client_profile_id, recorded_by_user_id`. Casts: `interested` bool, `sentiment` → `ViewingSentiment`. Relations: `viewing`, `submittedBy`, `recorder`, `categories` (belongsToMany via reasons). `ownerPayload(): array` (anonymised shape). Unique `viewing_id` (one per viewing, BR-44). |
| `app/Domains/Viewings/Models/ViewingFeedbackCategory.php` | `viewing_feedback_categories` (global reference; `active` scope). Seeded codes: `PRICE_HIGH, LOCATION_FAR, ROOM_SIZE, CONDITION, FURNISHING, OTHER` (`ViewingFeedbackCategorySeeder`). |
| `app/Domains/Viewings/Models/ViewingStatusHistory.php` | append-only (`UPDATED_AT = null`); `scopeChronological`. |

### Services and method signatures
| File | Methods |
|---|---|
| `app/Domains/Viewings/Services/ViewingLifecycle.php` | `schedule(PropertyListing $listing, ClientProfile $client, Carbon $scheduledAt, ?User $escort, ?User $actor, ?ClientInquiry $inquiry = null, ?string $notes = null): Viewing`; `assignEscort(Viewing, User $escort, ?User $actor = null): void`; `confirm(Viewing, ?User $actor = null): void`; `reschedule(Viewing, Carbon $newTime, ?User $actor = null, ?string $reason = null): void`; `complete(Viewing, ?User $actor = null, ?Carbon $completedAt = null, ?array $feedback = null): void` (feedback keys: `interested, sentiment, comments, ownerSummary`; requires escort + BR-44 minimum); `recordFeedback(Viewing, array $feedback, ?User $actor = null): ViewingFeedback`; `cancel(Viewing, ?User $actor, string $reason): void`; `markNoShow(Viewing, ?User $actor = null, ?string $reason = null): void`; `allocateReference(Workspace\|int, ?Branch $branch = null): AllocatedReference`. |
| `app/Domains/Viewings/Services/OwnerInsightsQuery.php` | `forOwner(OwnerProfile $owner): array` → exact keys `total_viewings_completed`, `reason_responses`, `min_responses`, `percentages_disclosed`, `reason_percentages` (withheld `[]` below threshold), `timeline` (each `{date, interested, owner_summary}`). Threshold = `AppSetting::current()->viewing_feedback_min_responses` (default 3, UD-17). Only `completed` viewings count (BR-43); only `owner_summary`/`interested`/date cross the boundary; never `comments`, client name or profile id (BR-45). |

### Enums
- `Enums/ViewingStatus.php`: `scheduled, confirmed, completed, cancelled, no_show, rescheduled`; `transitions()` — `scheduled → confirmed|completed|cancelled|no_show|rescheduled`; `confirmed → completed|cancelled|no_show|rescheduled`; `rescheduled → confirmed|completed|cancelled|no_show|rescheduled`; `completed|cancelled|no_show` terminal.
- `Enums/ViewingSentiment.php`: `positive, neutral, negative`.

### Exceptions
- `Exceptions/InvalidViewingTransition.php`.

### Policies (registered in `AppServiceProvider`)
- `Policies/ViewingPolicy.php`: `view`/`manage` require `manage viewings` + workspace; `complete`/`recordFeedback` require `record viewing feedback` + workspace. **No owner/client self-service method** and **no `BranchAccess` wiring** (docblock only). Owner insight read is intentionally not a `ViewingPolicy` action — it is the `OwnerInsightsQuery` service over the owner's own listings.

### Migrations (verified columns)
- `2026_06_12_000000_create_viewings_table.php`: `workspace_id, listing_id, property_id, property_unit_id, client_profile_id, branch_id, staff_user_id, inquiry_id, viewing_reference, scheduled_at, completed_at, status, staff_notes, cancellation_reason`.
- `2026_06_12_000100_create_viewing_status_history_table.php`.
- `2026_06_12_000200_create_viewing_feedback_categories_table.php`.
- `2026_06_12_000300_create_viewing_feedback_table.php`: `workspace_id, viewing_id, interested, sentiment, comments, owner_summary, submitted_by_client_profile_id, recorded_by_user_id`, unique `viewing_id`.
- `2026_06_12_000400_create_viewing_feedback_reasons_table.php` (pivot viewing_feedback ↔ category).
- `2026_06_12_100000_add_viewing_settings_to_app_settings_table.php` (`viewing_feedback_min_responses`).

### Existing tests (service/policy level — **no HTTP tests**)
- `tests/Feature/Viewings/ViewingLifecycleTest.php` (302 lines)
- `tests/Feature/Viewings/ViewingFeedbackTest.php` (103)
- `tests/Feature/Viewings/OwnerInsightsQueryTest.php` (187)
- `tests/Feature/Viewings/ViewingsIsolationTest.php` (147)
- `tests/Feature/Viewings/ViewingSeederTest.php` (96)

### Existing operations vs gaps
**Existing:** schedule against live listing (BR-40), future check (BR-41), escort collision check (BR-42), inquiry conversion on schedule, assign escort, confirm/reschedule/complete/no-show/cancel, BR-44 feedback minimum on completion, upsert feedback, reference allocation, owner insights with UD-17 threshold.
**Missing:**
1. HTTP layer (controllers/routes/FormRequests/tests).
2. `BranchAccess` in `ViewingPolicy`.
3. **Client self-service policy methods** (`viewOwn`, `confirmOwn`/`rescheduleOwn`/`cancelOwn`) — client stories §5.6 ask clients to confirm/reschedule/cancel upcoming viewings; no policy method exists today. This client action surface is **BLOCKED** until a decision/policy addition is made (spec in §E/§H). A client read of their own viewings is also not covered by a policy method.
4. Owner-facing HTTP exposure of `OwnerInsightsQuery` (the only read that crosses the boundary; no route exists).
5. No owner-facing raw viewing rows — by design (UD-17); do not add one.

---

## B. HTTP route contract

Mounted in `routes/workspace.php` inside `Route::middleware('module:acquisition')->group(...)`. All PROPOSED.

### Staff routes (`Viewings\Http\Controllers\ViewingController`)

| Method | URI | Route name | Middleware | Module gate | Role/permission gate | Status |
|---|---|---|---|---|---|---|
| GET | `/viewings` | `viewings.index` | — | `module:acquisition` | `manage viewings`; branch-scoped (UD-01) | PROPOSED |
| POST | `/viewings` | `viewings.store` | `throttle:30,1` | `module:acquisition` | `manage viewings`; branch of listing/escort accessible | PROPOSED |
| GET | `/viewings/{viewing}` | `viewings.show` | — | `module:acquisition` | `manage viewings` + branch | PROPOSED |
| POST | `/viewings/{viewing}/confirm` | `viewings.confirm` | `throttle:30,1` | `module:acquisition` | `manage viewings` + branch | PROPOSED |
| POST | `/viewings/{viewing}/reschedule` | `viewings.reschedule` | `throttle:30,1` | `module:acquisition` | `manage viewings` + branch | PROPOSED |
| POST | `/viewings/{viewing}/assign-escort` | `viewings.assign-escort` | `throttle:30,1` | `module:acquisition` | `manage viewings` + branch + assignee branch | PROPOSED |
| POST | `/viewings/{viewing}/complete` | `viewings.complete` | `throttle:30,1` | `module:acquisition` | `record viewing feedback` + branch (Receptionist lacks it) | PROPOSED |
| POST | `/viewings/{viewing}/feedback` | `viewings.feedback` | `throttle:30,1` | `module:acquisition` | `record viewing feedback` + branch | PROPOSED |
| POST | `/viewings/{viewing}/cancel` | `viewings.cancel` | `throttle:30,1` | `module:acquisition` | `manage viewings` + branch; `reason` required | PROPOSED |
| POST | `/viewings/{viewing}/no-show` | `viewings.no-show` | `throttle:30,1` | `module:acquisition` | `manage viewings` + branch | PROPOSED |

### Owner insights route (`Viewings\Http\Controllers\OwnerInsightsController`)

| Method | URI | Route name | Middleware | Module gate | Role/permission gate | Status |
|---|---|---|---|---|---|---|
| GET | `/owner/viewing-insights` | `viewings.owner-insights` | — | `module:acquisition` | Identity-based: authenticated user's active workspace-scoped `OwnerProfile` (owner or client with no owner profile → 403/404). No permission. `OwnerInsightsQuery::forOwner($owner)` only. | PROPOSED |

### Client portal routes (controller `Viewings\Http\Controllers\ClientViewingController`)

| Method | URI | Route name | Middleware | Module gate | Role/permission gate | Status |
|---|---|---|---|---|---|---|
| GET | `/my/viewings` | `viewings.client.index` | — | `module:acquisition` | Identity-based own viewings (needs new `viewOwn` policy — see §E) | **BLOCKED** (policy gap) |
| GET | `/my/viewings/{viewing}` | `viewings.client.show` | — | `module:acquisition` | own viewing | **BLOCKED** (policy gap) |
| POST | `/my/viewings/{viewing}/confirm` | `viewings.client.confirm` | `throttle:30,1` | `module:acquisition` | own viewing | **BLOCKED** (policy gap) |
| POST | `/my/viewings/{viewing}/reschedule` | `viewings.client.reschedule` | `throttle:30,1` | `module:acquisition` | own viewing | **BLOCKED** (policy gap) |
| POST | `/my/viewings/{viewing}/cancel` | `viewings.client.cancel` | `throttle:30,1` | `module:acquisition` | own viewing | **BLOCKED** (policy gap) |

**NOT REQUIRED:** owner raw viewing list/detail, owner CSV export (page requirement asks for CSV export — no export service exists and exporting raw viewings would cross UD-17; mark descoped in `06` unless a decision extends the anonymised payload), direct owner/client messaging (BR-84).

---

## C. Controller architecture

| Controller | Responsibility |
|---|---|
| `ViewingController` | Staff viewing calendar/list/show; schedule and all staff transitions; feedback recording. |
| `OwnerInsightsController` | Resolve the actor's workspace `OwnerProfile`, return the exact `OwnerInsightsQuery::forOwner()` payload (Inertia page or JSON per the owner page contract). |
| `ClientViewingController` | Own-viewing portal read/actions — **only after** the identity policy methods are added; otherwise omit from this implementation run and report blocked. |

Controllers map `InvalidViewingTransition` → 422 `ValidationException` (`ListingController::runTransition` pattern), let service `ValidationException` (escort collision, past time, missing feedback minimum, etc.) bubble as 422, and call `broadcastResourceChanged('viewings', '<action>', $viewing->id, $viewing->workspace_id)`.

The owner insights controller must never accept an `owner_profile_id` from the request; it derives the owner from `$user->ownerProfileIn($workspace)`. If the user has none, abort 404 (do not reveal whether an owner profile exists elsewhere).

## D. FormRequest contracts

Location `app/Domains/Viewings/Http/Requests/`.

| FormRequest | Fields (bold required) | Rules |
|---|---|---|
| `StoreViewingRequest` | **`listing_id`**, **`client_profile_id`**, **`scheduled_at`**, `staff_user_id` nullable, `inquiry_id` nullable, `notes` nullable | `listing_id` workspace listing; `client_profile_id` workspace client profile; `scheduled_at` date (future/collision enforced by `ViewingLifecycle`); `staff_user_id` workspace staff user (closure rule); `inquiry_id` workspace inquiry |
| `RescheduleViewingRequest` | **`scheduled_at`**, `reason` nullable | date; future/collision re-checked by service |
| `AssignEscortRequest` | **`staff_user_id`** | workspace staff user |
| `CompleteViewingRequest` | `completed_at` nullable date, `feedback` nullable array with `interested` bool, `sentiment` in `ViewingSentiment` values, `comments` nullable string, `owner_summary` nullable string; `feedback` required for the BR-44 minimum | service enforces "escort required" and "feedback minimum" |
| `ViewingFeedbackRequest` | **`interested`**, `sentiment` nullable in `ViewingSentiment`, `comments` nullable string, `owner_summary` nullable string, `category_ids` nullable array of ids in `viewing_feedback_categories` (active) | `category_ids` exists in global `viewing_feedback_categories`; service upserts one feedback per viewing (BR-44) |
| `CancelViewingRequest` | **`reason`** | string max 500 (service rejects empty) |
| `NoShowViewingRequest` | `reason` nullable | string max 500 |

Service-owned business rules: listing published+available (BR-40), future (BR-41), escort collision (BR-42), escort presence for completion, BR-44 feedback minimum, transition map, inquiry conversion on schedule.

## E. Policy and authorization matrix

| Operation | System Admin | Branch Manager | Property Specialist (`Staff`) | Receptionist | Property Owner | Client |
|---|---|---|---|---|---|---|
| Viewing index/show | ✅ | ✅ `manage viewings` | ✅ `manage viewings` | ✅ `manage viewings` | ⛔ | ⛔ |
| Schedule/reschedule/assign/cancel/no-show | ✅ | ✅ `manage viewings` | ✅ `manage viewings` | ✅ `manage viewings` | ⛔ | ⬜ (blocked) |
| Complete | ✅ | ✅ `record viewing feedback` | ✅ `record viewing feedback` | ⛔ (schedule-only BAC matrix) | ⛔ | ⬜ |
| Record/amend feedback | ✅ | ✅ `record viewing feedback` | ✅ `record viewing feedback` | ⛔ | ⛔ | ⬜ |
| Owner viewing insights | — | — | — | — | 🔑 own `OwnerProfile`, aggregates only | ⛔ |
| Client own viewing read/confirm/reschedule/cancel | — | — | — | — | — | 🔑 **policy method not yet implemented (BLOCKED)** |

Constraints:
- **Branch isolation (prerequisite):** add `BranchAccess::canAccess($user, $viewing->branch_id, $workspaceId)` to staff policy actions `view/manage/complete/recordFeedback`; index scoped by branch. The Receptionist's `manage viewings` is branch-limited like any staff permission.
- **Workspace isolation:** policy workspace backstop; foreign-workspace → 404.
- **Owner privacy (UD-17/BR-45):** owner insights only; never return raw `Viewing` rows, `comments`, client identity or `client_profile_id` to an owner. Timeline entries must be exactly `{date, interested, owner_summary}`. Enforce minimum cohort via the service (do not re-implement threshold logic in the controller).
- **Escort rule (BR-42):** `complete` requires `staff_user_id` (service enforces); permission `record viewing feedback` additionally limits who completes.

## F. Request, response and Inertia contracts

| Page | Component | Props |
|---|---|---|
| Staff viewing calendar/list | `Viewings/Index` | `viewings: {data: ViewingRow[], ...pagination}`, `filters: {status, branch_id, staff_user_id, from, to, listing_id, client_profile_id}`, `visible_branches`, `can_complete`, `feedback_categories` |
| Staff viewing detail | `Viewings/Show` | `viewing: ViewingDetail`, `can_complete`, `feedback_categories` |
| Owner insights | `Viewings/OwnerInsights` | `insights: {total_viewings_completed, reason_responses, min_responses, percentages_disclosed, reason_percentages, timeline}` — **exact service payload, no additions** |
| Client own viewings | `Viewings/ClientIndex` / `ClientShow` | (BLOCKED; when unblocked: own rows only, no `comments` or internal `staff_notes`?) |

Proposed shapers:
- `ViewingRow`: `id, viewing_reference, status, scheduled_at, completed_at, branch: {id, name}, listing: {id, listing_reference, title}, property: {id, property_code, name}, unit: {id, unit_code}, client_profile: {id, display_name?}, staff: {id, first_name, last_name} | null, feedback: {interested, sentiment, categories: [codes]} | null`.
- `ViewingDetail`: row + `staff_notes`, `cancellation_reason`, `inquiry_id`, `status_history: [{id, old_status, new_status, changed_by_user_id, reason, created_at}]`, `feedback: {id, interested, sentiment, comments, owner_summary, category_ids, recorded_by_user_id, submitted_by_client_profile_id}` (staff only).
- Owner insights payload: copied verbatim from `OwnerInsightsQuery::forOwner()`; do **not** add a `viewings` list, client fields, staff identifiers or raw comments. If the owner page needs per-property breakdown, that would require a new service method + decision — mark as not implemented.

**Nonexistent fields flagged:** no `viewings.type` (in-person/virtual in the staff story is not modelled — record as gap in `06`), no `viewings.follow_up` relation, no feedback CSV/export payload, no `viewing_feedback_categories` workspace scoping (global table).

## G. Pest v4 feature test matrix

Existing tests (keep): 5 files in §A (34 `it()` cases). **Proposed** `tests/Feature/Viewings/ViewingsHttpTest.php`:

| Area | Proposed tests |
|---|---|
| Staff index/show | guest redirect; user without `manage viewings` → 403; Receptionist/Staff/BM/Admin allowed; branch-scoped index (UD-01) with unassigned staff seeing nothing; cross-branch viewing 404 for restricted staff, allowed for unrestricted Admin; foreign workspace 404; filters (status, branch_id intersected, staff_user_id, date range) |
| Schedule | creates `scheduled` viewing + history + reference; inquiry converts on booking; listing not live → 422 (BR-40); past time → 422 (BR-41); escort collision → 422 (BR-42); missing permission → 403/404; suppress branch foreign listing |
| Transitions | confirm/reschedule/no-show/cancel happy paths + history rows; cancel without reason → 422; illegal transition (e.g. completed→confirmed) → 422 not 500; reschedule re-checks future/collision |
| Complete + feedback | complete without escort → 422; complete without feedback minimum → 422; complete + feedback works and stamps `completed_at`; Receptionist gets 404/403 on complete and feedback; feedback upsert (late amendment) one row per viewing; invalid sentiment/category → 422 |
| Owner insights | owner gets exact keys and no identity leak (`comments`, client name/profile id absent); below minimum cohort withholds percentages (`percentages_disclosed=false`); threshold read from AppSetting; owner sees only own listings; non-owner/user with no owner profile → 404; staff do not get the owner route payload (or fall through to 403 if no owner profile) |
| Privacy | feedback `owner_summary` only in owner payload; no raw client data in any owner prop |
| Broadcast/regression | resource change dispatched on mutations; existing 34 tests unchanged |

Do not write HTTP tests for the BLOCKED client portal routes until the policy methods exist.

## H. Dependencies and implementation order

**Prerequisites:** `00` §13 row W2 — `BranchAccess` in `ViewingPolicy`; client portal policy decision (new identity methods `viewOwn`/`manageOwn` plus the service calling `confirm`/`reschedule`/`cancel` with the client actor; existing service methods accept `?User $actor`, so the service may need no change, but a policy + product decision is required). **Blocked:** client viewing portal until that policy/decision; owner CSV export; virtual/in-person viewing `type` (no column).

**Service methods to reuse:** §A. **Policies to update:** `ViewingPolicy` (branch). **Module registry:** none (gate via `module:acquisition`). **Other dependencies:** `Listings` (schedule gates on listing), `Acquisition` (`InquiryLifecycle::convert` on schedule), `Profiles` (`ClientProfile`, `OwnerProfile`), `Property` (`ReferenceAllocator`, `SequenceType::Viewing`), `Settings` (`viewing_feedback_min_responses`), `Users` (escort workspace user). **External blockers:** none.

**Implementation order:**
1. Wire `BranchAccess` into `ViewingPolicy` + branch-scoped index.
2. `ViewingController` staff index/show/schedule/confirm/reschedule/assign/complete/feedback/cancel/no-show + routes + requests + tests.
3. `OwnerInsightsController` + route + tests (exact payload keys).
4. Leave the client portal routes out until the policy decision; record blocked.
5. Broadcasts, `pint --dirty`, targeted Pest run.

## I. Z.ai Single-Domain Execution Brief (W2)

```text
You are implementing the W2 VIEWINGS HTTP surface for Housing_4_Raajje (Laravel 13, Pest 4).

Read first:
- docs/architecture/http-backend-plan/00-PREREQUISITES-AND-GATES.md
- docs/architecture/http-backend-plan/07-HTTP-CONTRACT-STANDARDS.md
- docs/architecture/http-backend-plan/02-VIEWINGS-HTTP.md (this plan)
- Reference: app/Domains/Listings/Http/Controllers/ListingController.php,
  app/Domains/Listings/Policies/ListingPolicy.php, routes/workspace.php,
  tests/Feature/Listings/ListingHttpTest.php

Scope — implement ONLY the Viewings HTTP layer described in 02-VIEWINGS-HTTP.md:
1. Wire BranchAccess into ViewingPolicy (view/manage/complete/recordFeedback) on staff
   permission paths; add branch-scoped index query logic. Keep policy semantics:
   Receptionist (manage viewings) is schedule-only and never complete/feedback.
2. Add FormRequests under app/Domains/Viewings/Http/Requests/ per §D.
3. Add ViewingController and OwnerInsightsController under
   app/Domains/Viewings/Http/Controllers/. Reuse ViewingLifecycle and OwnerInsightsQuery.
   Map InvalidViewingTransition to 422 ValidationException like
   ListingController::runTransition. Dispatch broadcastResourceChanged on mutations.
4. Register the PROPOSED staff and owner-insights routes in routes/workspace.php inside
   Route::middleware('module:acquisition')->group(...) (do NOT create a viewings module).
   Use the route names, whereNumber constraints and throttles from §B. Do NOT implement
   the BLOCKED client portal routes (/my/viewings...) — no identity policy exists; report
   them as blocked.
5. Owner insights: derive the owner from the authenticated user's workspace-scoped
   OwnerProfile; never accept an owner_profile_id; return the exact OwnerInsightsQuery
   payload (keys: total_viewings_completed, reason_responses, min_responses,
   percentages_disclosed, reason_percentages, timeline with exactly date/interested/
   owner_summary). Never expose raw viewing rows, client identity or comments to owners.
6. Add Pest v4 HTTP tests (tests/Feature/Viewings/ViewingsHttpTest.php) covering §G.
   Keep all existing Viewings tests passing.

Constraints:
- Match code conventions in 07. Do not invent fields/enums/permissions/services.
  Do not modify frontend files. Do not add a viewings module row.
- Run `docker compose exec app vendor/bin/pint --dirty` and
  `docker compose exec app php artisan test tests/Feature/Viewings`.

Finish with a report of files changed/created, routes added, tests run with pass/fail
counts, blocked items (client portal routes), and confirmation that no out-of-scope files
were modified.
```
