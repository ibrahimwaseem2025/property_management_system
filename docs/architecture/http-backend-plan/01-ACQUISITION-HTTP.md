# 01 — ACQUISITION HTTP (W1)

> Scope: `client_inquiries`, `property_matches`, `match_runs`, `rental_applications`.
> **No `app/Domains/Acquisition/Http/` directory or acquisition route exists today.**
> Every route in §B is `PROPOSED` unless marked otherwise.
> Follows `07-HTTP-CONTRACT-STANDARDS.md` and `00-PREREQUISITES-AND-GATES.md`.

---

## A. Existing implementation inventory

### Models (exact paths)
| File | Table / notes |
|---|---|
| `app/Domains/Acquisition/Models/ClientInquiry.php` | `client_inquiries`; fillable: `workspace_id, branch_id, listing_id, property_id, inquiry_reference, contact_name, contact_phone, contact_email, source, subject, message, assigned_to_user_id, created_by_user_id`. `status` and `client_profile_id` are **not** fillable (lifecycle-owned via `forceFill`). Relations: `branch`, `listing`, `property`, `clientProfile`, `assignedTo`, `creator`, `statusHistory`. Scopes: `open`, `status`. |
| `app/Domains/Acquisition/Models/RentalApplication.php` | `rental_applications`; fillable: `workspace_id, application_reference, listing_id, property_unit_id, client_profile_id, branch_id, assigned_to_user_id, source, requested_start_date, requested_duration_months, offered_monthly_rent, currency_code, message, submitted_at, reviewed_by_user_id, reviewed_at, decision_reason`. `status` is **not** fillable. Relations: `listing`, `unit`, `clientProfile`, `branch`, `assignedTo`, `reviewer`, `lease`, `statusHistory`. Scopes: `open`, `status`. `isOpen()`; `canTransitionTo`/`assertTransitionTo`. |
| `app/Domains/Acquisition/Models/PropertyMatch.php` | `property_matches`; fillable: `workspace_id, match_run_id, client_profile_id, client_preference_id, listing_id, property_unit_id, match_score, match_reason, match_source, generated_at, reviewed_by_user_id`. `status` is **not** fillable. Relations: `run`, `clientProfile`, `clientPreference`, `listing`, `unit`, `reviewer`. Scopes: `live`, `forClient`. **No status-transition writer exists** (§A gaps). |
| `app/Domains/Acquisition/Models/MatchRun.php` | `match_runs`; fillable: `workspace_id, client_profile_id, client_preference_id, trigger, status, candidates_evaluated, matches_created, generated_at, generated_by_user_id`. Relations: `clientProfile`, `clientPreference`, `generatedBy`, `matches`. |
| `app/Domains/Acquisition/Models/InquiryStatusHistory.php` | append-only (`UPDATED_AT = null`); `scopeChronological`. |
| `app/Domains/Acquisition/Models/ApplicationStatusHistory.php` | append-only (`UPDATED_AT = null`); `scopeChronological`. |

### Services and method signatures
| File | Methods |
|---|---|
| `app/Domains/Acquisition/Services/InquiryLifecycle.php` | `create(Workspace $workspace, array $data, ?User $actor): ClientInquiry` (data keys: `clientProfile`, `listing`, `property`, `branch`, `contactName`, `contactPhone`, `contactEmail`, `source`, `subject`, `message`, `assignedTo`); `identify(ClientInquiry, ClientProfile, ?User): void`; `assign(ClientInquiry, User $staff, ?User $actor = null): void`; `beginProgress(ClientInquiry, ?User $actor = null): void`; `convert(ClientInquiry, ?User $actor = null, ?string $reason = null): void`; `close(ClientInquiry, ?User $actor, string $reason): void`; `allocateReference(Workspace\|int, Branch): AllocatedReference`. |
| `app/Domains/Acquisition/Services/ApplicationLifecycle.php` | `submit(PropertyListing $listing, ClientProfile $client, array $data): RentalApplication` (data keys: `source`, `requestedStartDate`, `requestedDurationMonths`, `offeredMonthlyRent`, `message`, `assignedTo`, `inquiry`); `beginReview(RentalApplication, User $reviewer): void`; `requestInformation(RentalApplication, User $reviewer, string $note): void`; `resumeReview(RentalApplication, User $reviewer): void`; `approve(RentalApplication, User $actor, ?string $note = null): void`; `reject(RentalApplication, User $actor, string $reason): void`; `withdraw(RentalApplication, ?User $actor, ?string $reason = null): void`; `markConverted(RentalApplication, ?User $actor): void` (lease-service only); `markNotSelected(RentalApplication, User $actor, string $reason): void` (lease-service only). |
| `app/Domains/Acquisition/Services/MatchmakerService.php` | `run(ClientProfile $client, MatchRunTrigger $trigger, ?User $staff = null, ?ClientPreference $preference = null): MatchRun`; protected `evaluateCandidates`, `scoreListing`, `assertMatchable`; private `defaultPreference`. |
| `app/Domains/Acquisition/Jobs/RunMatchmakerJob.php` | queued wrapper (`tries = 3`) calling `MatchmakerService::run()`. |

### Enums
- `Enums/InquiryStatus.php`: `new, assigned, in_progress, converted, closed`; `transitions()` — `new → assigned|in_progress|converted|closed`, `assigned → in_progress|converted|closed`, `in_progress → assigned|converted|closed`, `converted|closed` terminal.
- `Enums/InquirySource.php`: `portal, phone, walk_in, web, other`.
- `Enums/ApplicationStatus.php`: `draft, submitted, under_review, additional_information_required, approved, rejected, withdrawn, converted_to_lease`; `open()` = `submitted, under_review, additional_information_required, approved`; `transitions()` — `draft → submitted`; `submitted → under_review|withdrawn`; `under_review → additional_information_required|approved|rejected|withdrawn`; `additional_information_required → under_review|withdrawn`; `approved → withdrawn`; `rejected|withdrawn|converted_to_lease` terminal (converted only via lease service `markConverted`).
- `Enums/ApplicationSource.php`: `client_portal, staff_match, walk_in`.
- `Enums/MatchRunStatus.php`: `running, completed, failed`.
- `Enums/MatchRunTrigger.php`: `manual, listing_published, scheduled`.
- `Enums/MatchSource.php`: `matchmaker, staff`.
- `Enums/PropertyMatchStatus.php`: `suggested, contacted, dismissed, converted`.

### Exceptions
- `Exceptions/InvalidInquiryTransition.php`, `Exceptions/InvalidApplicationTransition.php`, `Exceptions/MatchmakerBlocked.php` (all extend `RuntimeException`).

### Policies (registered in `AppServiceProvider`)
- `Policies/ClientInquiryPolicy.php`: `view` (`view inquiries` or `manage inquiries` + workspace), `manage` (`manage inquiries` + workspace).
- `Policies/PropertyMatchPolicy.php`: `view` + `manage` both require `manage matches` + workspace.
- `Policies/RentalApplicationPolicy.php`: `view` + `manage` require `manage applications` + workspace; `viewOwn` and `withdrawOwn` are identity-based via workspace-scoped `ClientProfile` ownership.

### Migrations (exact columns verified)
- `database/migrations/2026_06_11_000000_create_client_inquiries_table.php`: `workspace_id, branch_id, listing_id, property_id, client_profile_id, assigned_to_user_id, inquiry_reference, contact_name, contact_phone, contact_email, source, subject, message, status, created_by_user_id` (+ timestamps).
- `2026_06_11_000100_create_inquiry_status_history_table.php`.
- `2026_06_11_000200_create_match_runs_table.php`: `workspace_id, client_profile_id, client_preference_id, trigger, status, candidates_evaluated, matches_created, generated_at, generated_by_user_id`.
- `2026_06_11_000300_create_property_matches_table.php`: `workspace_id, match_run_id, client_profile_id, client_preference_id, listing_id, property_unit_id, match_score, match_reason, match_source, status, generated_at, reviewed_by_user_id`.
- `2026_06_11_000400_create_rental_applications_table.php`: `workspace_id, application_reference, listing_id, property_unit_id, client_profile_id, branch_id, assigned_to_user_id, source, requested_start_date, requested_duration_months, offered_monthly_rent, currency_code, message, status, submitted_at, reviewed_by_user_id, reviewed_at, decision_reason`.
- `2026_06_11_000500_create_application_status_history_table.php`.
- `2026_06_11_100000_add_application_settings_to_app_settings_table.php` (`max_open_applications_per_client`, `min/max_lease_term_months` — see `AppSetting::current()` usage in `ApplicationLifecycle`).
- `2026_12_19_000002_widen_rental_application_status_column_on_pgsql.php` (status widened to hold `additional_information_required`).

### Events / jobs / notifications
- `Jobs/RunMatchmakerJob.php` (no acquisition broadcast events defined in the domain; wire generic `ResourceChanged` from controllers per `07`).

### Existing tests (service/policy level — **no HTTP tests**)
- `tests/Feature/Acquisition/InquiryTest.php` (250 lines)
- `tests/Feature/Acquisition/ApplicationLifecycleTest.php` (520 lines)
- `tests/Feature/Acquisition/MatchmakerTest.php` (361 lines)
- `tests/Feature/Acquisition/MatchRunTest.php` (147 lines)
- `tests/Feature/Acquisition/AcquisitionAuthorizationTest.php` (270 lines)
- `tests/Feature/Acquisition/AcquisitionSeederTest.php` (145 lines)

### Existing operations vs gaps
**Existing (service layer):** create/identify/assign/progress/convert/close inquiry; submit/review/request-information/resume/approve/reject/withdraw application; run matchmaker (queued); reserve/release listing on application approval/withdrawal; reference allocation; history rows.
**Missing:**
1. **No HTTP layer** (controllers/routes/FormRequests/Inertia pages/tests).
2. **No `BranchAccess` wiring** in any acquisition policy (docblock only).
3. **No service writer for `PropertyMatch` follow-up status** (`suggested → contacted | dismissed`; `converted` is lease-service territory — `PropertyMatchStatus` exists but no transition map/method). `PropertyMatch::$fillable` does not include `status`. A controller must not assign it. → `PATCH /matches/{id}/status` is **BLOCKED** until a small service method/lifecycle exists (spec in §H).
4. **No client-facing match policy** (`PropertyMatchPolicy` has no `viewOwn`), so a client "my matches" read is not designed.
5. **No inquiry-creation policy for Receptionist vs specialist distinction beyond the permission check** (both hold `manage inquiries`).

---

## B. HTTP route contract

All URIs are workspace-relative: mounted at `/w/{workspace}` with name prefix `workspace.` when multi-tenant, or at root in single-tenant mode (`bootstrap/app.php`). Add to `routes/workspace.php` inside `Route::middleware('module:acquisition')->group(...)`. Middleware column lists domain-specific middleware; `auth`, `verified`, workspace resolution are added by the mount. **No route below exists today.**

### Staff routes (controller `Acquisition\Http\Controllers\InquiryController`, `MatchController`, `ApplicationController`)

| Method | URI | Route name | Middleware | Module gate | Role/permission gate | Status |
|---|---|---|---|---|---|---|
| GET | `/inquiries` | `inquiries.index` | — | `module:acquisition` | `view inquiries` or `manage inquiries`; branch-scoped index (UD-01) | PROPOSED |
| POST | `/inquiries` | `inquiries.store` | `throttle:30,1` | `module:acquisition` | `manage inquiries`; branch of created inquiry must be accessible | PROPOSED |
| GET | `/inquiries/{clientInquiry}` | `inquiries.show` | — | `module:acquisition` | `view inquiries`/`manage inquiries` + branch | PROPOSED |
| POST | `/inquiries/{clientInquiry}/identify` | `inquiries.identify` | `throttle:30,1` | `module:acquisition` | `manage inquiries` + branch | PROPOSED |
| POST | `/inquiries/{clientInquiry}/assign` | `inquiries.assign` | `throttle:30,1` | `module:acquisition` | `manage inquiries` + branch | PROPOSED |
| POST | `/inquiries/{clientInquiry}/progress` | `inquiries.progress` | `throttle:30,1` | `module:acquisition` | `manage inquiries` + branch | PROPOSED |
| POST | `/inquiries/{clientInquiry}/close` | `inquiries.close` | `throttle:30,1` | `module:acquisition` | `manage inquiries` + branch; `reason` required | PROPOSED |
| GET | `/matches` | `matches.index` | — | `module:acquisition` | `manage matches`; branch-scoped | PROPOSED |
| GET | `/matches/{propertyMatch}` | `matches.show` | — | `module:acquisition` | `manage matches` + branch (via listing branch) | PROPOSED |
| POST | `/matches/run` | `matches.run` | `throttle:10,1` | `module:acquisition` | `manage matches` | PROPOSED |
| PATCH | `/matches/{propertyMatch}/status` | `matches.status` | `throttle:30,1` | `module:acquisition` | `manage matches` + branch | **BLOCKED** (no service writer — §A gap 3) |
| GET | `/applications` | `applications.index` | — | `module:acquisition` | `manage applications`; branch-scoped | PROPOSED |
| GET | `/applications/{rentalApplication}` | `applications.show` | — | `module:acquisition` | `manage applications` + branch | PROPOSED |
| POST | `/applications/{rentalApplication}/review` | `applications.review` | `throttle:30,1` | `module:acquisition` | `manage applications` + branch | PROPOSED |
| POST | `/applications/{rentalApplication}/request-information` | `applications.request-information` | `throttle:30,1` | `module:acquisition` | `manage applications` + branch; `note` required | PROPOSED |
| POST | `/applications/{rentalApplication}/resume-review` | `applications.resume-review` | `throttle:30,1` | `module:acquisition` | `manage applications` + branch | PROPOSED |
| POST | `/applications/{rentalApplication}/approve` | `applications.approve` | `throttle:30,1` | `module:acquisition` | `manage applications` + branch | PROPOSED |
| POST | `/applications/{rentalApplication}/reject` | `applications.reject` | `throttle:30,1` | `module:acquisition` | `manage applications` + branch; `reason` required | PROPOSED |
| POST | `/applications/{rentalApplication}/withdraw` | `applications.withdraw` | `throttle:30,1` | `module:acquisition` | `manage applications` + branch (staff withdrawal) | PROPOSED |

### Client portal routes (controller `Acquisition\Http\Controllers\ClientApplicationController`)

| Method | URI | Route name | Middleware | Module gate | Role/permission gate | Status |
|---|---|---|---|---|---|---|
| GET | `/my/applications` | `applications.client.index` | — | `module:acquisition` | Authenticated workspace member; identity: `viewOwn` across own client profile rows | PROPOSED |
| GET | `/my/applications/{rentalApplication}` | `applications.client.show` | — | `module:acquisition` | `RentalApplicationPolicy::viewOwn` (404 otherwise) | PROPOSED |
| POST | `/my/applications` | `applications.client.store` | `throttle:30,1` | `module:acquisition` | Identity-based: authenticated user's active workspace-scoped `ClientProfile` (service gates profile/listing/terms) | PROPOSED |
| POST | `/my/applications/{rentalApplication}/withdraw` | `applications.client.withdraw` | `throttle:30,1` | `module:acquisition` | `RentalApplicationPolicy::withdrawOwn` (404 otherwise) | PROPOSED |

**NOT REQUIRED (documented, not implemented):**
- `GET /my/matches` — no client page requirement; `PropertyMatchPolicy` has no `viewOwn`. Do not add without a decision (would need a new policy method).
- Public marketplace listings/inquiry endpoints — D-4 descopes the public marketplace; listings discovery already exists at `listings.client.index`.

**Why each route exists:** inquiries/application routes map to receptionist/staff/manager page requirements (`receptionist-dashboard.md` §Inquiries, `property-specialist-dashboard.md` §3.2/3.7, `client-user-stories.md` §5.2/5.3); match routes map to `property-specialist-dashboard.md` §Assignment "Process property-to-client matches" and `branch-manager-dashboard.md` §Matching; client routes map to `client-user-stories.md` §5.3.

---

## C. Controller architecture

| Controller | Responsibility | Mirrors |
|---|---|---|
| `InquiryController` | Staff inquiry queue index/show + `create`, `identify`, `assign`, `progress`, `close` actions. | `ListingController` (staff) |
| `MatchController` | Staff match queue index/show + `run` (queues `RunMatchmakerJob` or calls service — see §F). No status endpoint until blocked prerequisite is done. | `ListingController` |
| `ApplicationController` | Staff application queue index/show + review workflow transitions. | `ListingController` |
| `ClientApplicationController` | Authenticated client's own applications: list, show, submit, withdraw. | `ClientListingController` (authenticated portal read) |

- All extend `App\Http\Controllers\Controller`, are `final`, resolve the workspace from `$request->attributes->get('workspace')` (copy `ListingController::currentTenant()`), use `request->validate()` / FormRequests, call the lifecycle service, map typed exceptions to 422, and dispatch `broadcastResourceChanged('acquisition', '<action>', <id>, <workspaceId>)` (or resource keys `inquiries`, `applications`, `matches` — choose one stable key per resource and record it in the page contract).
- No controller writes `status`, `client_profile_id`, `converted_to_lease`, or match follow-up status.
- Client controller resolves the client profile from the authenticated user in the active workspace (`$user->clientProfileIn($workspace)`); it must never accept `client_profile_id` from the client payload.

## D. FormRequest contracts

Location: `app/Domains/Acquisition/Http/Requests/`. All rules validate shape; service gates remain in the lifecycle classes. All tenant-scoped ids validated with closure rules / `Rule::exists(...)->where('workspace_id', $workspaceId)`.

| FormRequest | Fields (required in **bold**) | Rules |
|---|---|---|
| `StoreInquiryRequest` | `client_profile_id` nullable; `listing_id` nullable; `property_id` nullable; `branch_id` nullable; **`contact_name`** nullable string max 255 (required unless `client_profile_id` present — service enforces the "profile XOR name+contact" invariant); `contact_phone` nullable string max 50; `contact_email` nullable email max 255; `source` nullable in `InquirySource`; `subject` nullable string max 255; `message` nullable string; `assigned_to_user_id` nullable workspace user | `client_profile_id`/`listing_id`/`property_id`/`branch_id` must exist in the active workspace; service `InquiryLifecycle::create` enforces identifiability and branch routing |
| `IdentifyInquiryRequest` | **`client_profile_id`** | exists in active workspace |
| `AssignInquiryRequest` | **`assigned_to_user_id`** | workspace user (closure rule) |
| `CloseInquiryRequest` | **`reason`** | string max 500 (service also rejects empty) |
| `RunMatchRequest` | **`client_profile_id`** | workspace client profile; service `assertMatchable` (active, verified phone, default preference with max budget — BR-17). `trigger` fixed to `manual` server-side |
| `StoreApplicationRequest` | **`listing_id`**, **`requested_start_date`**, **`requested_duration_months`**, `offered_monthly_rent` nullable, `message` nullable, `source` nullable in `ApplicationSource` (staff only), `inquiry_id` nullable, `assigned_to_user_id` nullable | `listing_id` workspace listing; dates/terms validated by `ApplicationLifecycle` (start ≥ today, duration within settings bounds BR-53, rent positive and ≤ DECIMAL(12,2) ceiling; BR-32/BR-33 gates). Client endpoint ignores/rejects a client-supplied `source` (forces `client_portal`) and never accepts `client_profile_id` |
| `RequestInformationRequest` | **`note`** | string max 1000 |
| `ApproveApplicationRequest` | `note` nullable | string max 1000 |
| `RejectApplicationRequest` | **`reason`** | string max 500 |
| `WithdrawApplicationRequest` | `reason` nullable | string max 500 |
| `UpdateMatchStatusRequest` (BLOCKED) | **`status`** | in `PropertyMatchStatus` values reachable by staff (`contacted`, `dismissed`); `converted` excluded (lease service) |

Business rules kept in services: identifiability, branch resolution, application submit gates (client active, listing published+available+unexpired, terms bounds, BR-32 cap, BR-33 open-application-per-client-per-unit), reservation walk, transition maps, insufficient reason.

## E. Policy and authorization matrix

Legend: ✅ allowed (through the listed permission + branch/workspace gates), ⛔ denied, 🔑 identity-based self-service, ⬜ not applicable.

| Operation | System Admin | Branch Manager | Property Specialist (`Staff`) | Receptionist | Property Owner | Client |
|---|---|---|---|---|---|---|
| Inquiry view/list | ✅ (all) | ✅ `view inquiries` | ✅ `view inquiries` | ✅ `view inquiries` | ⛔ | ⛔ |
| Inquiry create/manage/identify/assign/progress/close | ✅ | ✅ `manage inquiries` | ✅ `manage inquiries` | ✅ `manage inquiries` | ⛔ | ⛔ |
| Match view/manage/run | ✅ | ✅ `manage matches` | ✅ `manage matches` | ⛔ (no `manage matches`) | ⛔ | ⛔ |
| Application staff view/review/approve/reject/withdraw | ✅ | ✅ `manage applications` | ✅ `manage applications` | ⛔ (no `manage applications`) | ⛔ | ⛔ |
| Application submit | ⛔ (no client profile) | ⛔ | ✅ via client profile only (identity) | ⛔ | ⛔ | 🔑 own active client profile |
| Own application view/withdraw | — | — | — | — | ⛔ | 🔑 `viewOwn` / `withdrawOwn` |

Constraints:
- **Workspace isolation:** every row must be in the active workspace; `BelongsToWorkspace` + policy workspace backstop → foreign workspace 404.
- **Branch isolation (prerequisite, §C of `00`):** staff operations must add `BranchAccess::canAccess($user, $row->branch_id, $workspaceId)` to the policies (inquiry/application have `branch_id`; property match has no `branch_id` — resolve through `$match->listing->branch_id`, guard null listing). Index queries scoped with `BranchAccess::scopeVisibleTo` / intersect `branch_id` filter.
- **Ownership:** client paths only via `ClientProfile` identity; never accept ids from the payload.
- **Sensitive data:** inquiry contact PII (name/phone/email) is staff-facing; do not expose it on any client surface. Application payloads show the applicant's own data only.
- **Four-eyes:** none in Acquisition (approval here is operational, not BR-52). Do not invent a four-eyes gate.

## F. Request, response and Inertia contracts

All page routes return `Inertia::render(...)`; mutations return `back()->with('success', __('...'))` (copy `ListingController`). Message keys must be added to `resources/js/i18n/{en,no}.ts` only when frontend work starts; for backend-only W1 the implementation may use plain `__('acquisition...')` keys existing in `lang/{en,no}/acquisition.php` — **verify whether `lang/*/acquisition.php` exists before adding new keys** (if absent, add both locales per AGENTS.md localization rule).

| Page | Component | Props (exact shape) |
|---|---|---|
| Inquiry list | `Acquisition/Inquiries/Index` | `inquiries: {data: InquiryRow[], current_page, last_page, total, per_page}`, `filters: {q, status, branch_id, source, assigned_to_user_id}`, `visible_branches` (from `BranchAccess::visibleBranches`), `can_manage` |
| Inquiry detail | `Acquisition/Inquiries/Show` | `inquiry: InquiryDetail` (row + contact fields + `status_history`), `can_manage` |
| Match queue | `Acquisition/Matches/Index` | `matches: {data: MatchRow[], ...pagination}`, `filters: {client_profile_id, status, listing_id}` |
| Match detail | `Acquisition/Matches/Show` | `match: MatchDetail` (`id, match_run_id, client_profile: {id, user:{id, first_name,last_name}?}, listing:{id, listing_reference, title, monthly_rent, currency_code}, property_unit_id, match_score, match_reason, match_source, status, generated_at, reviewed_by_user_id`) — `reviewed_by` actor only |
| Application list | `Acquisition/Applications/Index` | `applications: {data: ApplicationRow[], ...pagination}`, `filters: {q, status, branch_id, listing_id}` |
| Application detail | `Acquisition/Applications/Show` | `application: ApplicationDetail` (row + `status_history` + `can_*` flags) |
| Client applications list | `Acquisition/Applications/ClientIndex` | `applications: {data: ClientApplicationRow[], ...pagination}` |
| Client application detail | `Acquisition/Applications/ClientShow` | `application: ClientApplicationDetail` |

**Proposed row shapers (no API Resource classes — follow `ListingController::row()`):**

- `InquiryRow`: `id, inquiry_reference, status, source, subject, contact_name, contact_phone, contact_email, branch: {id, name}, listing: {id, listing_reference} | null, assigned_to: {id, first_name, last_name} | null, created_at, updated_at` (contact fields staff-only; omitted entirely on any portal surface).
- `InquiryDetail`: row + `property: {id, property_code, name} | null`, `client_profile: {id} | null`, `message`, `status_history: [{id, old_status, new_status, changed_by_user_id, reason, created_at}]`.
- `MatchRow`: `id, status, match_score, match_source, generated_at, client_profile: {id, display_name?}`, `listing: {id, listing_reference, title, monthly_rent, currency_code}`, `listing_branch_id`, `match_run_id`.
- `ApplicationRow`: `id, application_reference, status, source, requested_start_date, requested_duration_months, offered_monthly_rent, currency_code, submitted_at, branch: {id, name}, listing: {id, listing_reference, title}, client_profile: {id, display_name?}`.
- `ApplicationDetail`: row + `message`, `decision_reason`, `assigned_to`, `reviewed_by`, `property_unit: {id, unit_code}`, `status_history`, `lease: {id, lease_reference, status} | null` (lease link may be null).
- `ClientApplicationRow/Detail`: only the applicant's own fields; **excluded:** `assigned_to_user_id` identity, reviewer identity, internal decision notes beyond `decision_reason` for the applicant, other clients' data, branch internal IDs if not needed.

**JSON:** no JSON-only endpoint is required beyond Inertia props. Do not build a REST API.

**Nonexistent fields flagged:** there is no `payments`/`lease` column on `rental_applications` (the `lease` is a `hasOne` through `leases.application_id`); no `property_match.branch_id`; no `property_match.status` mass-assignable writer; no `rental_application.documents` column/relation (application document uploads are not modelled in R4 — the client story "upload documents" is a gap; see `06`).

**`POST /matches/run` behaviour:** validate `client_profile_id`, resolve the `ClientProfile` in the active workspace, verify `manage matches` + branch access derived from the client's branch/profile (client has `branch_id`; if a branchless client is denied by `BranchAccess`, document that), then dispatch `RunMatchmakerJob::dispatch($client, MatchRunTrigger::Manual, $user)` and return `back()->with('success', ...)`. This keeps the HTTP request fast and reuses the existing job. The controller must not call `MatchmakerService` directly if the job is the established async path; if tests need synchronous results, use `Queue::fake()` + assert dispatch, matching `MatchRunTest.php` ("dispatches the matchmaker job onto the queue").

**`other` client visibility note:** the matchmaker row itself is staff-only; the client learns of matches via staff follow-up. Do not expose `PropertyMatch` to the client without a decision.

## G. Pest v4 feature test matrix

Existing tests (must keep passing, do not rename): the 6 files listed in §A (74 `it()` cases). **Proposed HTTP tests** — create `tests/Feature/Acquisition/AcquisitionHttpTest.php` (and/or per lane). Cover at minimum:

| Area | Proposed test cases |
|---|---|
| Inquiry list/show | guest redirected; user without `view inquiries` → 403; Receptionist/Staff/BM/Admin can list; scoped to branch assignments (`BranchAccess` deny-by-default for unassigned staff); foreign-workspace inquiry → 404; cross-branch inquiry → 404 for restricted staff, visible for Admin/BM; filters `status`, `branch_id` intersected with allow-list; pagination shape |
| Inquiry create | creates `new` inquiry + history row + reference; anonymous walk-in with name+phone works; missing identifiable contact → 422; `close` without reason → 422; illegal transition (e.g. closed→progress) → 422 not 500; identify twice → 422 |
| Matches | unpermitted user → 404/403; index branch scoped; `run` dispatches `RunMatchmakerJob` and returns redirect; running for inactive/unverified client → 422 (`MatchmakerBlocked` mapped); cross-workspace client id → 422/404; `PATCH status` remains absent until the service writer exists (assert 404/route-not-defined or skip with note — do not implement BLOCKED route) |
| Application staff | unpermitted Receptionist → 403/404; index scoped to branch; approve reserves listing (availability `reserved` + listing history); approve when already reserved → 422; reject requires reason and releases reservation; request-information requires note and sets status; illegal transitions → 422; cross-workspace → 404; cross-branch → 404 |
| Application client | non-owner client gets 404 on show/withdraw; own client can submit (`submitted` + history + reference) and withdraw; submit on non-live listing → 422; submit with past start date / out-of-bounds duration → 422; second open application on same unit → 422 (BR-33 friendly path); cap reached (BR-32) → 422; payload never contains another client's data or `client_profile_id` from request |
| Privacy | owner/client endpoints never expose inquiry contact PII or other clients' applications; application payload key test (client surface) |
| Broadcast/regression | resource-change broadcast dispatched on mutations; existing 74 service/policy tests unchanged |

Use `postJson` for JSON validation assertions; follow `ListingHttpTest.php` workspace/team setup helpers.

## H. Dependencies and implementation order

**Prerequisites:** `00` §13 row W1 — `BranchAccess` in the three policies + branch-scoped index queries; FormRequests; routes. **Blocked item:** match status follow-up needs a service (e.g. a method on a `MatchLifecycle` or `MatchmakerService` with a transition map `suggested → contacted|dismissed`, `contacted → dismissed|converted?`, with `converted` reserved for the lease service; `reviewed_by_user_id` set to actor). Until that exists, do not add the status route; document it in the final report.

**Service methods to reuse (exact):** listed in §A. **Policies to update:** `ClientInquiryPolicy`, `PropertyMatchPolicy`, `RentalApplicationPolicy` (+ `AppServiceProvider` already registers them). **Module registry:** none. **Other domain dependencies:** `Listings` (`PropertyListing::scopeSearchable`, availability reservation), `Profiles` (`ClientProfile`, `ClientPreference`, `IdentityVault` not needed), `Property` (`ReferenceAllocator`/`SequenceType::Inquiry|Application`), `Users` (workspace user validation), `Settings` (`AppSetting` term bounds, `max_open_applications_per_client`). **External blockers:** none (SMS UD-11 unrelated).

**Recommended implementation order:**
1. Wire `BranchAccess` into the three policies + helpers; add service-level tests for deny-by-default staff.
2. `StoreInquiryRequest` + `InquiryController` (index/show/store/identify/assign/progress/close) + routes/tests.
3. `ApplicationController` staff lane (index/show + review transitions) + tests.
4. `ClientApplicationController` + routes + tests.
5. `MatchController` (index/show/run) + tests; leave `matches.status` for a follow-up change once the writer exists.
6. Broadcasts + final `pint --dirty` + targeted Pest run report.

## I. Z.ai Single-Domain Execution Brief (W1)

```text
You are implementing the W1 ACQUISITION HTTP surface for Housing_4_Raajje (Laravel 13, Pest 4).

Read first (authoritative for this task):
- docs/architecture/http-backend-plan/00-PREREQUISITES-AND-GATES.md
- docs/architecture/http-backend-plan/07-HTTP-CONTRACT-STANDARDS.md
- docs/architecture/http-backend-plan/01-ACQUISITION-HTTP.md (this plan)
- Reference implementation: app/Domains/Listings/Http/Controllers/ListingController.php,
  app/Domains/Listings/Http/Controllers/ClientListingController.php,
  app/Domains/Listings/Policies/ListingPolicy.php, routes/workspace.php (listings block),
  tests/Feature/Listings/ListingHttpTest.php

Scope — implement ONLY the Acquisition HTTP layer described in 01-ACQUISITION-HTTP.md:
1. Wire BranchAccess (app/Domains/Branches/Services/BranchAccess.php) into
   ClientInquiryPolicy, PropertyMatchPolicy and RentalApplicationPolicy on staff
   permission paths; add branch-scoped index query logic. Keep Owner/Client viewOwn
   paths identity-based and untouched.
2. Add FormRequests under app/Domains/Acquisition/Http/Requests/ exactly as specified in
   §D (fields, rules, workspace-scoped existence checks).
3. Add controllers InquiryController, MatchController, ApplicationController and
   ClientApplicationController under app/Domains/Acquisition/Http/Controllers/, reusing
   InquiryLifecycle, ApplicationLifecycle and MatchmakerService/RunMatchmakerJob. Do not
   duplicate business logic in controllers; map InvalidInquiryTransition /
   InvalidApplicationTransition / MatchmakerBlocked to 422 ValidationException exactly as
   ListingController::runTransition does.
4. Register only the PROPOSED routes in routes/workspace.php inside
   Route::middleware('module:acquisition')->group(...), with the route names, methods,
   whereNumber constraints and throttles from §B. Do NOT add the BLOCKED
   PATCH /matches/{propertyMatch}/status route — there is no service writer; record it as
   not implemented in your final report.
5. Implement Inertia::render responses with the exact component names and prop shapes in
   §F; use explicit row shapers; never expose other clients' data or inquiry contact PII
   on client surfaces. Dispatch broadcastResourceChanged on mutations.
6. Do not add a new module row or permissions. Do not touch the frontend (no Vue, TS,
   i18n, layouts, sidebar) even if no page component exists yet.
7. Add Pest v4 HTTP feature tests (tests/Feature/Acquisition/AcquisitionHttpTest.php or
   per-lane files) covering the matrix in §G: success + DB state + history rows;
   validation 422; illegal transitions 422 (never 500); guest redirect/401; missing
   permission 403 on index / 404 on row; foreign workspace 404; cross-branch 404 for
   restricted staff and allowed for unrestricted admin; ownership denials; privacy
   payload keys; matchmaker job dispatch. Keep all existing Acquisition tests passing.

Constraints:
- Follow conventions in 07-HTTP-CONTRACT-STANDARDS.md. Match the existing code style
  (declare(strict_types=1), curly braces, explicit return types, PHPDoc shapes).
- Never invent model fields, enum values, permissions or service methods. If a needed
  service method is missing, stop and report it instead of writing business logic in a
  controller.
- Run `docker compose exec app vendor/bin/pint --dirty` and the new/changed Pest files
  (`docker compose exec app php artisan test tests/Feature/Acquisition`). Do not run
  frontend build/tests.

Finish with a report listing: files changed/created, routes added, tests run with
pass/fail counts, any blocked items (PATCH match status), and confirmation that no
application/frontend files outside the stated scope were modified.
```
