# 06 — PAGE REQUIREMENT TRACEABILITY

> Every requirement/user story in `docs/page_requirements/**` mapped to the backend domain,
> endpoint group, current status and remaining work.
>
> **Status vocabulary (consistent across this document):**
> | Status | Meaning |
> |---|---|
> | **Implemented** | Backend code + HTTP route/controller + UI/Vue page + tests exist and were verified in the tree. |
> | **HTTP-complete** | Domain backend + HTTP controllers/routes exist; no Vue page wired yet. |
> | **Backend-complete** | Models, services, policies, migrations, tests exist; no HTTP route/controller and no UI. |
> | **Blocked** | Cannot be delivered until an unresolved prerequisite/decision/provider is resolved (stated per row). |
> | **Descoped** | Consciously not built per `DECISIONS.md` §3 / D-4 / schema reconciliation. |
>
> **Portal note:** the role-specific portals (`/admin`, `/manager`, `/staff`, `/receptionist`,
> `/owner`, `/client`) as route prefixes do **not exist** in the tree yet (architecture §13
> item 19). "Portal" below names the intended frontend portal per the requirement document;
> the backend endpoints are workspace-scoped and not tied to the future portal prefix.
>
> **Source files inspected:** `docs/page_requirements/global/global.md`,
> `docs/page_requirements/global/authentication_spec.md`,
> `docs/page_requirements/role_pages/{admin-dashboard,branch-manager-dashboard,client-user-stories,owner-dashboard,property-specialist-dashboard,receptionist-dashboard}.md`.
> `docs/page_requirements/role_pages/authentication-spec.md` **does not exist** (missing
> duplicate — see `00` §12 C2).

---

## 1. `global/global.md` — Public site

| Requirement group (source heading) | Role | Portal | Backend domain | Required endpoint group | Status | Remaining backend work / blockers |
|---|---|---|---|---|---|---|
| §1 Global chrome (top nav, island filters, search, List Properties, avatar menu, mobile nav, preview banner, dock, footer) | Public / all | public site | Frontend + Auth + Listings | Client discovery (`listings.client.index/show` EXISTING); auth/menu existing | **Descoped** (public marketplace) / presentational | Public marketplace is descoped by D-4; authenticated discovery is HTTP-complete. Nav/footer/dock/preview are purely presentational (no new endpoint). "List Properties" entry point relies on owner property registration (Implemented routes). |
| §2 Home hero search / featured / landlord CTA / branch footprint / why choose us / map teaser | Public | public site | Listings / Branches / Geography | Discovery + branch list | **Descoped** (public marketplace) / presentational | Branch footprint cards: branch data exists (`branches` module) but there is no public unauthenticated branch endpoint; static content is presentational. Public search is descoped. |
| §3 Search results sidebar/header/cards/pagination | Public | public site | Listings | `listings.client.index` (EXISTING) | **HTTP-complete** | Authenticated client discovery exists with `q`, `island_id`, `min_rent`, `max_rent`, `bedrooms`, `per_page`. Public/unauthenticated marketplace **Descoped (D-4)**. Sort control (price/recency) not in index ordering? (index orders by rent asc; no sort param) — minor HTTP gap if UI needs recency sort; not a page requirement blocker. Ratings/reviews/bookmark/review score are **Descoped** (not modelled). |
| §4 Property detail gallery/header/stats/about/amenities/reviews/location/payment schedule/digital sign-off/action card | Public | public site | Listings / Property / Leases / Acquisition | `listings.client.show` (EXISTING); viewing request, application submit, lease sign, payment schedule, owner block | **HTTP-complete** (listing detail) / **Blocked/Descoped** (rest) | Listing detail payload exists (`ClientListingController::present`). Reviews: **Descoped** (no model). Amenities: **Descoped** (NR per schema reconciliation). Payment schedule/lease sign: public/pre-auth flow is **Descoped** (requires authentication; D-4). Owner anonymised ID is presentational (listing payload excludes owner identity by design). "Request Viewing/Submit Application" become authenticated actions after W1/W2/W3 HTTP. |
| §5 Tenant-facing pre-auth capabilities (browse/search/sort/bookmark/reviews/viewing/application/sign/share/contact) | Public/Tenant | public site | Listings / Acquisition / Viewings / Leases / Chat | discovery + W1/W2/W3 | **Descoped** (pre-auth/public) / **HTTP-complete** (authenticated discovery) | Pre-auth apply/sign is D-4 descoped. Authenticated equivalents are W1/W2/W3 (Backend-complete + proposed HTTP). Bookmark/favorites/reviews/share are **Descoped** (no tables). Contact fields presentational. |
| §6 Landlord-facing pre-auth capabilities (List Your Property, messaging, return to dashboard, floating dock) | Owner (pre-auth) | public site | Property / Auth | property registration (EXISTING `property-registrations.*`); auth existing | **Implemented** (registration routes) / presentational | "Return to Dashboard"/dock are presentational. Landlord acquisition copy is presentational. |

---

## 2. `global/authentication_spec.md` — Unified auth

| Requirement group | Role | Portal | Backend domain | Required endpoint group | Status | Remaining backend work / blockers |
|---|---|---|---|---|---|---|
| §1 Landing / role selection (choose role, descriptions, redirect to correct flow) | All | public/auth | Auth | Fortify auth routes + `/register` (EXISTING) | **Implemented** (login/register) / presentational (role-selection UI) | Role-selection UI is frontend; role-specific Registration flows are partly covered by `H4rRegistrationTest` (`account_type` owner/client). Staff self-registration blocked (admin provisioning). |
| §2.1 Login (email/password, hints, errors, remember me, forgot/resend) | All | auth | Auth | Fortify login/password reset/verification (EXISTING) | **Implemented** | Login hints/UI presentational. Locked-account message covered by ban flow; check exact copy at frontend time. |
| §2.2 MFA (mandatory staff, optional external, OTP countdown/resend, backup codes) | Staff / Owner / Client | auth | Auth / Access | Fortify 2FA routes (EXISTING: TOTP + recovery codes, confirm, confirmPassword) | **Implemented** (TOTP) / **Blocked** (scope) | U3 open: implementation enforces super admin + workspace `Admin`/`Branch Manager` when `require_2fa_for_admins` is enabled, not "all staff". SMS OTP **Blocked (UD-11)**. Email OTP not implemented (TOTP only — flag). |
| §3.1 Client registration (full name, email, phone, password, demographics sex/DOB, preferences, email+phone verify, ToS) | Client | auth | Auth / Profiles | Fortify register + profile/preferences (EXISTING); `CreateNewUser` | **Implemented** (account, email verify) / **Blocked** (phone OTP, sex) | Sex is withheld (U1 open); phone OTP mechanism open (U12); SMS **Blocked (UD-11)**. Preferences exist (`client_preferences`). ToS acceptance checkbox presentational (no acceptance column verified — flag). |
| §3.2 Owner registration (name/email/phone/password, national ID/passport, address, bank details, email+phone verify, ToS) | Owner | auth | Auth / Profiles / IdentityRegistry | Fortify register + profile (EXISTING); `IdentityVault` (EXISTING) | **Implemented** (account/profile) / **Blocked** (phone verification) | Identity/payout capture exists via profile flows (vault-encrypted, BR-16). Phone verify open (U12); SMS Blocked (UD-11). ToS column not verified. |
| §3.3 Staff registration (Admin-provisioned only, invitation email, secure activation, first-login password+MFA, no self-register) | Staff / Admin | /admin | Auth / Users / Workspaces | `/admin/users` + workspace invitations + Fortify (EXISTING) | **Implemented** (admin provisioning/invitations) / **Blocked** (invitation activation MFA-onboarding specifics) | Self-registration blocked by provisioning model. "Set temp password / invitation" exists via workspace invitations and admin user create; staff-specific `staff_id`/job-title columns not modelled (flag: no staff_id column). MFA enable on first login presentational/2FA setup exists. |
| §4.1 Forgot password (email link, expiry, new password, strength) | All | auth | Auth | Fortify password reset (EXISTING) | **Implemented** | Password strength rules presentational/config; no custom policy field verified. |
| §4.2 Account recovery (lockout, identity verify via email/phone, sign out all devices) | All | auth | Auth / Users | Password reset (EXISTING); session listing/sign-out-all | **Blocked / Not implemented** | No active-sessions UI/endpoint and no phone-verification; account lockout after N failures not verified in Fortify config. No session-management endpoint found (only personal access tokens). |
| §5.1 Active sessions (view sessions, sign out selected/all, new-login warning) | All | profile | Auth | — | **Blocked** (not implemented) | No HTTP endpoint for session listing/sign-out-sessions in `routes/web.php`/`workspace.php`; Redis sessions exist but no management surface. |
| §5.2 Security policies (admin password complexity, enforce MFA all staff, session timeout, login history) | Admin | /admin | Access / Settings / Auth | `/admin/settings`, `/admin/users` (EXISTING) | **Blocked** (U3) / **Implemented** (MFA reset, 2FA enforcement toggle) | MFA scope U3 open; password complexity/session timeout settings not verified; login history/audit exists via activity log but not a dedicated "login history" view/endpoint. |
| §6.1 Email verification (link, block key actions, resend) | All | auth | Auth | Fortify email verification (EXISTING; `verified` middleware on workspace routes) | **Implemented** | — |
| §6.2 Onboarding checklists (client/owner/staff) | All | dashboards | Frontend | — | **Presentational** | Checklist content/UI only; no backend endpoint required. Onboarding workspace route exists (`/onboarding/workspace`). |
| §7.1 Shared auth UI patterns (consistent forms, inline validation, show/hide password, links) | All | auth | Frontend | — | **Presentational** | No backend work; validation exists in Fortify requests. |
| §7.2 Role-gated access (redirect to role dashboard, Access denied page, admin configures RBAC) | All | all portals | Access / Auth | Role/permission admin (EXISTING); role dashboards `/manager /staff /receptionist /owner /client` **do not exist** | **Implemented** (403 handling, admin RBAC) / **Blocked** (role portals) | Portal route prefixes/dashboards are planned (architecture §13 item 19); backend role permissions exist. |
| §8 Security/compliance (hashed passwords, HTTPS, auth event logging, rate limiting login/reset, lockout after N failures) | Admin | — | Auth / Security | Fortify + throttle (EXISTING) | **Implemented** (hashing, HTTPS, rate limit, activity logging) / **Blocked** (lockout policy) | Account lockout after N failures not verified; login-event audit partly via activity log. |

---

## 3. `role_pages/admin-dashboard.md` — System Administrator (`/admin`)

| Requirement group | Role | Portal | Backend domain | Endpoint group | Status | Remaining work / blockers |
|---|---|---|---|---|---|---|
| §1.1 System health/monitoring (metrics, uptime, pending verifications, API/error/sessions/DB, Redis/storage, recent activity, manual health check/backup status) | Admin | /admin | Operations | `/admin` overview + `overview/metrics`, `/admin/monitoring`, `/admin/health/*`, `/admin/system`, `/admin/backups` (EXISTING) | **Implemented** | Pending-verification counts exist through property registration queue; "total active leases/monthly revenue" metrics may lack dedicated query (verify) — treated as available through finance/lease counts in admin overview (not verified). |
| §1.2 User management (filter by role/branch/status, staff list/profiles/activity, list/create/edit/assign roles) | Admin | /admin | Users / Access / Workspaces | `/admin/users/*` (EXISTING) | **Implemented** | Branch filter exists via branch module/pivot; verify branch filter on user index (UserController). |
| §1.3 Branch management (list/create/edit/deactivate branches, manager assignment) | Admin | /admin | Branches | `/branches/*` (`module:branch`) (EXISTING) | **HTTP-complete** (no branch Vue page verified) | Branch HTTP exists; UI page not verified in `resources/js/Pages` (no `Branches` page found by earlier tree inspection? — verify; architecture §8 says Branches x2 pages exist). |
| §1.4 System-wide property oversight (filter, view all properties with anonymized owner/branch/status/rent/viewing count, view/edit any property) | Admin | /admin | Property / Listings | `/properties/*`, `/listings/*` (EXISTING) | **HTTP-complete** | Viewing count per property has no HTTP endpoint until W2 (owner insights is aggregates only; staff viewing count needs W2 index or a stats query — flag). "Owner anonymized" presentational/shaping decision. |
| §1.5 Audit logs (filter action/table/user/date; full history across login/approval/role/lease/payment/etc.; entries with timestamp/user/action/table/record/IP/details; expand JSON; export) | Admin | /admin | Operations | `/admin/activity` (redirect to activity log viewer), activity_log table (EXISTING) | **Implemented** (viewer/activity log) / **Blocked** (export) | Export audit logs has no endpoint/service (import/export descoped in DECISIONS §3; U14). Login/lease/payment entries depend on activity logging of those mutations (log names present). |
| §1.6 Security monitoring (failed logins 24h, active MFA users, suspicious/rate-limit, MFA status, force MFA reset, enforce MFA for admin/manager) | Admin | /admin | Access / Users / Auth | `/admin/users/{user}/reset-2fa`, 2FA enforcement setting (EXISTING) | **Implemented** (MFA reset/enforce) / **Blocked** (failed-login/rate-limit metrics) | Failed-login rate-limit metrics not verified as a query; U3 scope. |
| §1.7 System configuration (company name/logo/currency/timezone/branch details; property types/lease durations/payment methods/maintenance/fee percentages/deposit/renewal rules; email+sms providers/reminder schedules/notification templates/sender identity; rate limits/maintenance windows/feature flags; manual backup/status; global reference values: branches, islands, property types, rejection reasons, ticket categories, document types) | Admin | /admin | Settings / Notifications / Backups / Modules / Operations | `/admin/settings`, `/admin/mail*`, `/admin/backups/*`, `/admin/modules`, `/admin/workspaces/*`, `/admin/roles|permissions` (EXISTING) | **Implemented** (most) / **Blocked** (SMS provider, ticket categories, fee percentages universal) | SMS provider UD-11 Blocked. Fee percentages: no universal rate (U5/UD-03 — agreement-driven); payment methods/maintenance categories are enum constants, not editable master data (flag). "Ticket categories" descoped (tickets descoped). Rejection reasons: exist as enums/text, no dedicated table verified. Module window/rate-limit configs not verified. |

---

## 4. `role_pages/branch-manager-dashboard.md` — Branch Manager (`/manager`)

| Requirement group | Role | Portal | Backend domain | Endpoint group | Status | Remaining work / blockers |
|---|---|---|---|---|---|---|
| §2.1 Branch overview dashboard (summary cards, staff performance, branch activity feed) | Branch Manager | /manager | Property/Listings/Acquisition/Viewings/Leases/Finance/Maintenance (aggregations) | No `/manager` dashboard route/endpoint | **Blocked** (dashboard API absent) | Needs aggregation endpoints/services across domains (none exist) + portal route. Branch scoping via `BranchAccess` (prerequisite). |
| §2.2 Staff management (branch staff list, details, assign tasks/workload, edit/deactivate staff) | Branch Manager | /manager | Users / Workspaces / Branches | `/branches/{branch}/staff` (EXISTING), `/admin/users` super-admin only; no manager staff endpoints | **Backend-complete** (branch staff pivot) / **Blocked** (manager staff management) | No task assignment model/service exists (tasks are not modelled — flag). Manager-level staff edit/deactivate endpoints absent. |
| §2.3 Branch property portfolio (filter by status/district/owner/search, reassign specialist, verify pending, details incl. viewing history/maintenance) | Branch Manager | /manager | Property / Branches / Viewings | `/property-registrations/*`, `/properties/*` (EXISTING); viewing history via W2; maintenance via W5 | **HTTP-complete** (property) / **Backend-complete** (viewings/maintenance) | "Reassign properties between specialists" — no specialist-assignment column/model verified (flag). Property detail viewing history needs W2 endpoints; maintenance history needs W5. `BranchAccess` wired in PropertyPolicy (EXISTING). |
| §2.4 Branch lease management (filter/view lease list with reference/property/client/rent/dates/status/actions; view details, execute, terminate) | Branch Manager | /manager | Leases | W3 `leases.index/show`, execute/approve/terminate | **Backend-complete** | W3 HTTP (proposed). Manager holds `view leases`, `manage leases`, `approve leases`. |
| §2.5 Branch viewing management (branch calendar colour-coded, filter by staff, list with date/property/client/staff/status, edit/cancel) | Branch Manager | /manager | Viewings | W2 `viewings.index/show`, confirm/reschedule/cancel | **Backend-complete** | W2 HTTP (proposed) + `BranchAccess` wiring. |
| §2.6 Branch reports (revenue, occupancy, staff performance, viewing conversion, maintenance resolution times, lease renewals, preview + Excel export) | Branch Manager | /manager | Finance / Property / Viewings / Leases / Maintenance | No report endpoints exist | **Blocked** (not implemented) | No report services/endpoints; export descoped (U14/DECISIONS §3) — preview-only would need new aggregation services (not designed). |
| §2.7 Maintenance (branch only: view all, assign staff/contractors, approve costs, monitor/enforce timelines, escalate high-cost/unresolved to admin) | Branch Manager | /manager | Maintenance | W5 `maintenance.index/show/assign`, costs approve | **Backend-complete** | W5 HTTP (proposed). Contractor assignment **Descoped**; escalation **Blocked** (no escalation model/service). Branch scoping via `BranchAccess`. |
| Disputes (view escalated disputes, review details, resolve) | Branch Manager | /manager | — | — | **Descoped** | Support tickets/disputes descoped (`DECISIONS.md` §3, U14/UD-19). |

---

## 5. `role_pages/property-specialist-dashboard.md` — Staff / Property Specialist (`/staff`)

| Requirement group | Role | Portal | Backend domain | Endpoint group | Status | Remaining work / blockers |
|---|---|---|---|---|---|---|
| §3.1 Daily task dashboard (summary cards, priorities, recent activity, quick actions) | Staff | /staff | Cross-domain aggregations | No `/staff` dashboard/priority endpoint (activity log exists) | **Blocked** (dashboard API) | Task prioritisation has no model/service; summary counts would need aggregation endpoints. Activity feed exists via activity log (admin/agent viewer). |
| §3.2 Verification queue (filter type/status/branch/date, list, full submission, approve/reject/request changes) | Staff | /staff | Property / Profiles | `/property-registrations/*` (EXISTING), `/clients/*` verify/block (EXISTING) | **HTTP-complete** (property queue) / **HTTP-complete** (client profile lifecycle routes exist) | Combined "verification queue" across types is a UI composition; no single endpoint needed. Application queue review is W1. |
| §3.3 Viewing management (calendar, schedule with property/client/date/time/type/staff/notes, list, edit/cancel/complete/feedback, categories/sentiment/notes, follow-up/send lease application) | Staff | /staff | Viewings / Acquisition | W2 `viewings.*`; application submit via W1 | **Backend-complete** | W2 HTTP (proposed). Viewing `type` (in-person/virtual) column does not exist → **Descoped/gap** (flag). "Send lease application" = create application/lease via W1/W3. |
| §3.4 Lease management (filter/list, create with terms/docs, detail, send for signatures/execute/download/terminate) | Staff | /staff | Leases | W3 `leases.*` | **Backend-complete** | W3 HTTP (proposed). Staff cannot approve/terminate (four-eyes); "terminate" action from Staff UI is **denied** by permission (`approve leases` absent) — flag conflict with story; terminate is BM/Admin. |
| §3.5 Maintenance management (summary cards, filter, list, assign/update/add notes/resolve/escalate, detail) | Staff | /staff | Maintenance | W5 `maintenance.*` | **Backend-complete** | W5 HTTP (proposed). Escalation not modelled (Blocked); no summary-cards endpoint. |
| §3.6 Property portfolio (filter, list, view/edit, verify pending) | Staff | /staff | Property | `/properties/*`, `/property-registrations/*` (EXISTING) | **HTTP-complete** | Property viewing/maintenance summaries in detail depend on W2/W5. |
| §3.7 Client management (filter, list with active lease/viewings/maintenance, profile with history, contact/create lease/update preferences) | Staff | /staff | Profiles / Leases / Viewings / Maintenance | `/clients/*` (EXISTING); W2/W3/W5 for history | **HTTP-complete** (profiles) / **Backend-complete** (history) | Client history across leases/viewings/maintenance needs W2/W3/W5 list filters; no aggregated client-history endpoint exists (would be a new read). Clients list "active lease" indicator needs W3 lease query. |
| §3.8 Profile (own account) | Staff | /staff | Users / Auth | `/profile`, `/settings`, 2FA (EXISTING) | **Implemented** | Active sessions endpoints missing (see auth §5.1). |
| Assignment main scope (observe registrations, verify, process applications/inquiries, manage viewings, record feedback, matchmaker using max rent/location, prepare/execute leases, record rent/deposit/method, dual digital signatures, start/expiry calc, generate contract, record executing staff/date/duration) | Staff | /staff | Property / Acquisition / Viewings / Leases | Property EXISTING; W1/W2/W3 proposed | **Backend-complete** | All service operations exist; HTTP planned in W1–W3. Payment recording (rent/deposit/method) is W4 (`record payments`). |

---

## 6. `role_pages/receptionist-dashboard.md` — Receptionist (`/receptionist`)

| Requirement group | Role | Portal | Backend domain | Endpoint group | Status | Remaining work / blockers |
|---|---|---|---|---|---|---|
| Authentication & setup (login/logout/reset) | Receptionist | /receptionist | Auth | Fortify (EXISTING) | **Implemented** | — |
| Dashboard (today's appointments, open inquiries count/quick list, open tickets count, quick actions) | Receptionist | /receptionist | Viewings / Acquisition / Tickets | No dashboard endpoint; W1/W2 proposed; tickets Descoped | **Blocked** (dashboard API) / **Descoped** (tickets) | Summary endpoint absent; tickets descoped; quick actions are presentational routing to W1/W2 forms. |
| Inquiries (filter, list, create, detail, update status/assignment, activity timeline, create ticket, schedule viewing) | Receptionist | /receptionist | Acquisition / Viewings | W1 `inquiries.*`; W2 `viewings.store`; ticket Descoped | **Backend-complete** (inquiry lifecycle) | W1 HTTP (proposed). "Inquiry activity timeline (calls/messages/assignments)" — only status history exists; calls/messages not modelled (flag). Create ticket **Descoped**. |
| Appointments/viewings (filter, list, schedule branch-filtered, detail, reschedule, cancel, complete/no-show) | Receptionist | /receptionist | Viewings | W2 `viewings.*` | **Backend-complete** | W2 HTTP (proposed). Receptionist holds `manage viewings`; completion/feedback denied (BAC matrix) — "mark completed" story conflicts with policy → **Blocked by authorization matrix** (policy decision; Receptionist is schedule-only). |
| People/basic profiles (Clients/Owners tabs, search, list, detail basic fields, update basic contact, read-only summary counts, create tickets, link history) | Receptionist | /receptionist | Profiles / Acquisition / Viewings / Tickets | `/clients/*`, `/owners/*` (EXISTING) | **HTTP-complete** (profiles; Receptionist has `view client/owner profiles`, `manage client profiles`) | Link inquiry/appointment history needs W1/W2; tickets Descoped. Note: Receptionist has no `manage owner profiles` — owner contact update story is **denied by permission** (flag; BM/Admin manage owners). |
| Tickets/support routing (filter, list, create, detail, update status/assignment, notes, reassign, resolve/close) | Receptionist | /receptionist | — | — | **Descoped** | Support tickets descoped (`DECISIONS.md` §3, U14/UD-19); no model/table/service. |
| Profile (own account) | Receptionist | /receptionist | Users / Auth | `/profile`, `/settings` (EXISTING) | **Implemented** / **Blocked** (sessions) | Active-sessions/sign-out-everywhere endpoints missing (auth §5.1). |
| Navigation/layout (header, sidebar of 5 items, profile footer, centred container) | Receptionist | /receptionist | Frontend | — | **Presentational** | No backend work. |

---

## 7. `role_pages/owner-dashboard.md` — Owner (`/owner`)

| Requirement group | Role | Portal | Backend domain | Endpoint group | Status | Remaining work / blockers |
|---|---|---|---|---|---|---|
| §4.1 Home/portfolio dashboard (summary cards, financial summary, 12-month revenue chart, recent activity, quick actions) | Owner | /owner | Property / Finance / Viewings / Maintenance (aggregations) | No owner dashboard endpoint | **Blocked** (aggregation endpoint) | Needs new owner-dashboard aggregation service/endpoint across properties/payouts/viewings; financial summary can derive from payouts (backend-complete). |
| §4.2 My properties (filter, cards with viewing count/active lease, register property, edit details, availability toggle, property detail with gallery/leases/viewing stats, hide/deactivate listing) | Owner | /owner | Property / Listings / Viewings | `/property-registrations/*` (EXISTING self-service); property detail via `/properties/*`? Owner self-read policy exists (`PropertyPolicy`) | **Implemented** (registration routes) / **Backend-complete** (viewing stats) / **Blocked** (availability toggle, edit) | Availability toggle has **no writer/endpoint** (three-state lockdown; `reserved` from application, `rented` from lease; C6 in `00` §12). "Under maintenance" listing availability would need a new writer/decision. Owner property edit endpoint for approved property: no owner-specific route (staff `properties.update`); check `PropertyPolicy` self-service before claiming. Viewing counts need W2 staff/owner exposure (UD-17 constraints). Hide/deactivate is listing withdraw — owner route not present (Listings staff only) → **Blocked** (no owner withdraw endpoint). |
| §4.3 Leases (filter by status/property/tenant-anonymized, list, detail with tenant info/financial/timeline/contract/signatures, sign + download, request termination/non-renewal, status labels) | Owner | /owner | Leases | W3 `leases.client.index/show`, document download, sign; termination request | **Backend-complete** / **Blocked** (termination request) | W3 HTTP (proposed) + owner redaction shaping. Lease termination/non-renewal request model/service does not exist → **Blocked**. "Tenant anonymized until signed" needs shaping rule (flagged in W3 §F). |
| §4.4 Viewings & feedback (summary cards, filters, viewing list with anonymized client/staff/status/feedback category, full details as allowed, feedback analytics + CSV, anonymized timeline per property) | Owner | /owner | Viewings | W2 `viewings.owner-insights` (`OwnerInsightsQuery`) | **Backend-complete** | W2 owner-insights endpoint exposes only aggregates (UD-17 min cohort 3). **No raw owner viewing rows/list/detail** — those page blocks conflict with UD-17/BR-45 → **Descoped** (aggregate/timeline only). CSV export not provided → **Descoped/Blocked**. |
| §4.5 Earnings/payment tracking (summary cards, filter payments, ledger with anonymized tenant/gross/fee/net/status/receipt, details with breakdown, monthly/annual/tax statements, payout status/dates) | Owner | /owner | Finance | W4 `finance.owner.payouts.index/show`, statement download; `OwnerStatementPayload` | **Backend-complete** | W4 HTTP (proposed). Owner-facing ledger is payout/statement-based (anonymised); a per-payment ledger with tenant-anonymised lines is not currently a service (statement lines are receipt references + fee labels). Tax-ready annual report not modelled → **Descoped/Blocked**. |
| §4.6 Maintenance (summary cards, filter, list with ticket/property/issue/priority/status/date/assigned, details incl. vendor/contractor info, add notes/escalate, approve/acknowledge major costs) | Owner | /owner | Maintenance | W5 `maintenance.client.index/show/store/close/reopen` | **Backend-complete** | W5 HTTP (proposed) for own requests + public updates. Owner notes/escalation **Blocked** (no service); owner cost approval **Descoped** (`DECISIONS.md` §3); contractor/vendor info **Descoped** (no contractor model; cost vendor is staff-side). Owner sees limited updates, not internal assignment logic. |
| §4.7 Messages (inbox, conversation, send to staff or tenants mediated, start conversation linked to property/lease/maintenance) | Owner | /owner | Chat | `/chat/*` (EXISTING, gated `chat.enabled`); `Conversation` business context (maintenance conversation context exists) | **HTTP-complete** (platform chat) | Direct owner↔tenant messaging is **Descoped** — mediated only (BR-84). Conversation context helpers exist for maintenance; property/lease context linking needs verification. |
| §4.8 Profile (personal info, bank details, notification prefs, statement frequency, activity log) | Owner | /owner | Profiles / Users / Settings | `/profile`, `/owners/*`, user settings (EXISTING) | **Implemented** | Bank details are vault-encrypted and permission-gated; "statement frequency" setting may not exist in `UserSetting::$defaults` (verify; otherwise new setting). Activity log for own actions not obviously exposed (admin activity viewer only) — flag. |
| Assignment requirements — Properties (register form fields, auto-associate verified phone, auto-assign branch, availability three states, prevent marking available with active lease, hide under-maintenance from searches) | Owner | /owner | Property / Listings / Branches | Property registration EXISTING; branch resolver EXISTING (BR-20); availability rules in services | **Implemented** (registration/branch) / **Blocked** (owner availability toggle) | Verified-phone association is derived from profile (BR-14 gate); owner toggle blocked (C6); under-maintenance hiding requires availability value — not owner-writable; no new writer. |
| Assignment requirements — Rental Information (active lease status, anonymised lease info, viewing count, viewing dates/staff notes, aggregated rejection reasons) | Owner | /owner | Leases / Viewings | W2 owner insights; W3 lease viewOwn | **Backend-complete** | Viewing count/staff notes: only anonymised timeline (`owner_summary`) per UD-17; staff notes raw not exposed → **Descoped/limited**. Aggregated reasons via `OwnerInsightsQuery` (min cohort). |
| Assignment requirements — Earnings (monthly rental income, fees deducted, historical earnings, statements) | Owner | /owner | Finance | W4 owner payouts/statement | **Backend-complete** | W4 HTTP (proposed). |
| Assignment requirements — Communication (staff, mediated clients) | Owner | /owner | Chat | `/chat/*` (EXISTING) | **HTTP-complete** | Mediated only (BR-84). |

---

## 8. `role_pages/client-user-stories.md` — Client (`/client`)

| Requirement group | Role | Portal | Backend domain | Endpoint group | Status | Remaining work / blockers |
|---|---|---|---|---|---|---|
| §5.1 Dashboard Home (stat cards, active lease summary, upcoming viewings, notifications/messages summary, quick actions) | Client | /client | Leases / Viewings / Maintenance / Notifications | No client dashboard endpoint; W2/W3/W4/W5 proposed | **Blocked** (aggregation endpoint) | Needs aggregation endpoint (active lease, next payment, open maintenance, viewings, unread notifications). Individual data sources exist or are planned. |
| §5.2 Find a Home (search by location/max rent/rooms, filters availability/type/furnishing/lease duration, list, details, request viewing, submit application) | Client | /client | Listings / Acquisition / Viewings | `listings.client.index/show` (EXISTING); W1 application submit; W2 viewing request | **HTTP-complete** (discovery) / **Backend-complete** (application/viewing) | Discovery filters: `q`, island, rent band, bedrooms exist; availability/type/furnishing/lease duration filters are not in `ClientListingController` (property type/furnishing not on listing/unit? verify columns; lease term bounds are on listing `minimum/maximum_lease_months` but not filtered) → minor HTTP gap if UI requires, not in W-series scope. Client viewing request: W2 has no client-facing schedule/book endpoint (client story) — **Blocked** (needs policy + service actor; service `schedule` accepts actor but staff-gated by policy; could be a client request model/decision). |
| §5.3 My Applications (list, detail with property/documents/timeline, upload/update documents, respond to information request, withdraw, proceed to signing on approval) | Client | /client | Acquisition / Leases | W1 `applications.client.*`; W3 lease | **Backend-complete** | W1/W3 HTTP (proposed). Application document upload: no application file/ownership relation in R4 (`rental_application` is not a `FileOwner` yet; `ModuleSeeder` acquisition `files=false`) → **Blocked/not modelled**. "Respond to staff request for more information": no client response endpoint/service (only staff `resumeReview`); would need a service/decision → **Blocked**. |
| §5.4 My Lease (overview, timeline, contract PDF download, digital sign, request extension/renewal, lease status) | Client | /client | Leases | W3 `leases.client.*`, document download, sign | **Backend-complete** | W3 HTTP (proposed). Request extension/renewal **Blocked** (no request model/service). Timeline derived from status history + signature rows (available). |
| §5.5 Payments (summary next due/outstanding, history with date/type/amount/method/status, pay online with method/reference/proof, receipts download, status labels pending/paid/partial/overdue/failed/refunded) | Client | /client | Finance | W4 `finance.client.*`; `PaymentPolicy::viewOwn`, `RentSchedulePolicy::viewOwn` | **Backend-complete** | W4 HTTP (proposed). Pay online **Blocked** (no client writer/gateway; payments recorded by staff). Status labels: **payments have no status** (C5 in `00` §12); derive from `rent_schedules.status` + payment `type`; `failed`/`refunded` semantics partly absent (refund is a `Payment` type; "failed" not modelled) → flagged conflict. Receipts download: no dedicated receipt PDF service; proof file download exists via file item — receipt download is **Blocked/not implemented**. |
| §5.6 Viewing Management (upcoming viewings with staff/status, confirm/reschedule/cancel, history with feedback category, notes/outcomes) | Client | /client | Viewings | W2 client portal routes | **Backend-complete** / **Blocked** (policy) | W2 client routes are **Blocked** on missing identity policy methods (`viewOwn`/actions); see `02` §E/§H. Feedback category and outcome visibility: client sees own viewing history; feedback comments are staff-private → shaping rule needed. |
| §5.7 Maintenance (summary counts, report with property/category/priority/description/photos, list, detail with status timeline/staff updates, confirm resolution/reopen) | Client | /client | Maintenance | W5 `maintenance.client.*` | **Backend-complete** | W5 HTTP (proposed). Photos: maintenance request is a `FileOwner` (files capability on) — upload route needs entity-file/owner-file wiring (existing generic `EntityFileController` pattern) or a dedicated upload endpoint; report describes attaching photos → **prerequisite HTTP wiring** (not yet a maintenance route). Reopen service actor check **verify**. |
| §5.8 Messages (inbox, conversation history, send to staff/owners mediated, start conversation linked to property/application/lease/maintenance) | Client | /client | Chat | `/chat/*` (EXISTING, `chat.enabled`) | **HTTP-complete** (platform chat) | Direct owner messaging is **Descoped** (BR-84); mediated only. Context links for property/application/lease/maintenance: maintenance context exists; others need verification. |
| §5.9 Profile Management (summary, update personal info, rental preferences, change password, notification prefs, activity log, request role upgrade) | Client | /client | Profiles / Users / Auth | `/profile`, `/clients/*` self-service, `/settings`, Fortify (EXISTING) | **Implemented** (profile/prefs/password) / **Blocked** (activity log, role upgrade) | Activity log self-view not exposed (admin viewer only) — flag. Role upgrade Client→Owner is **Descoped** (`DECISIONS.md` §3). Sex/DOB update: U1 open (sex column withheld; DOB stored non-indexed — verify profile update endpoint). |
| Notes/assignment requirements (search, fixed lease terms monthly–multi-year, applications, sign lease, track payments, lease info, maintenance, mediated communication, notifications for renewals/payments/maintenance via SMS or email, branch organisation) | Client | /client | All | W1–W5 + existing auth | **Backend-complete** (services) / **Blocked** (SMS) | Email notifications implemented (renewal reminders, payment recorded, maintenance submitted); **SMS Blocked (UD-11)**. Branch organisation: branches exist, client has branch; `BranchAccess` server-side. |

---

## 9. Cross-cutting requirement gaps (not tied to a single page)

| Item | Source | Status | Notes / blocker |
|---|---|---|---|
| Role portals `/manager`, `/staff`, `/receptionist`, `/owner`, `/client` | assignment + role docs | **Blocked (planned)** | Architecture §13 item 19; no route prefix/pages exist. Backend HTTP work is a prerequisite. |
| `public marketplace` | global.md §3–5 | **Descoped** | D-4 (`DECISIONS.md` §4) — no unauthenticated discovery; authenticated client discovery exists. |
| Support tickets/disputes | receptionist, branch manager | **Descoped** | `DECISIONS.md` §3 (U14/UD-19); no model. |
| Amenities | owner/global | **Descoped** | `SCHEMA-RECONCILIATION.md` §4.C (NR). |
| Reviews/ratings | global | **Descoped** | No table/model/service. |
| Direct owner↔client messaging | owner/client | **Descoped** | BR-84 mediated only (`MediatedConversationService`). |
| Owner availability toggle / owner listing withdraw | owner §4.2 | **Blocked** | Three-state lockdown; no owner writer for listing availability (`ListingLifecycle` has no availability setter; `withdraw` owner route absent). |
| Owner/client lease renewal or termination requests | owner §4.3, client §5.4 | **Blocked** | No request model/service; renewal is staff `draftRenewal`, termination is manager `terminate`. |
| Client online payment & receipt PDF | client §5.5 | **Blocked** | No payment gateway/client payment writer; no receipt PDF service (proof file item exists). |
| Owner notes/escalation on maintenance | owner §4.6 | **Blocked** | No service path; `progress` is staff lane with no actor assertion. |
| Owner maintenance cost approval | owner §4.6 | **Descoped** | `DECISIONS.md` §3 descope list. |
| Contractor assignment | branch manager §2.7, owner §4.6 | **Descoped** | No contractor model; `MaintenanceLifecycle::assign` accepts workspace staff only. |
| Viewing type (in-person/virtual) | staff §3.3 | **Blocked / not modelled** | No column; would need migration/decision. |
| Branch reports / role dashboards / staff performance metrics | branch manager §2.6, staff §3.1, admin §1.1 | **Blocked** | No aggregation endpoints/services (reports/export descoped via U14). |
| Application document upload / client response to info request | client §5.3 | **Blocked** | Acquisition module `files=false`; no application file owner relation; no client-response service (only staff `resumeReview`). |
| Receipt/statement annual & tax reports | owner §4.5 | **Blocked** | Only `OwnerStatementPayload` monthly payout statement exists. |
| Active sessions / sign-out everywhere / login history | auth §5.1–5.2, role profiles | **Blocked** | No HTTP endpoints; session store exists. |
| Phone OTP verification / SMS | auth §3.1–3.2, client/owner notifications | **Blocked (UD-11)** | SMS provider unchosen; phone-verification mechanism open (U12). |
| MFA for all staff roles | auth §2.2/§5.2 | **Blocked (U3)** | Open decision; current implementation narrower. |
| Client `sex` capture | auth §3.1, client profile | **Blocked (U1)** | Column withheld; additive later. |
| Audit-log export, import/export features | admin §1.5, branch §2.6 | **Descoped** | `DECISIONS.md` §3 (U14). |
| Role upgrade Client→Owner | client §5.9 | **Descoped** | `DECISIONS.md` §3. |
| Notifications delivery (email/in-app) | assignment FR-2 | **Implemented** | Delivery-logged mail + in-app; SMS **Blocked (UD-11)**. |
| Workspace/branch organisation | assignment | **Implemented** (workspaces/branches) / **HTTP-complete** (branch routes) | BranchAccess prerequisite for W1–W5. |

---

## 10. Purely presentational requirements (no new backend endpoint)

| Area | Source |
|---|---|
| Global chrome (nav, footer, mobile menu, avatar menu, preview banner, floating dock) | `global.md` §1 |
| Home page modules (hero copy, featured section, CTA band, why-choose-us, map teaser) | `global.md` §2 |
| Search results presentation (cards layout, badges, sort control UI, pagination UI) | `global.md` §3 |
| Login/register UI hints, show/hide password, inline validation, "already have account" links | `authentication_spec.md` §2.1, §7.1 |
| Onboarding checklists content | `authentication_spec.md` §6.2 |
| Role-selection landing descriptions | `authentication_spec.md` §1 |
| Sidebar/navigation/layout (all dashboards) | `admin`, `branch-manager`, `property-specialist`, `receptionist`, `owner`, `client` layout sections |
| Summary-card and chart rendering (as long as the aggregation endpoints exist for the data) | `admin` §1.1, `branch-manager` §2.1, `property-specialist` §3.1, `owner` §4.1/4.4/4.5/4.6, `client` §5.1/5.7 |
| "Access denied" page rendering | `authentication_spec.md` §7.2 (403 handling already exists) |
| Notification badge/count display | role dashboards (`HandleInertiaRequests` share already provides unread counts) |

Where a presentational item also needs data whose endpoint is listed as Blocked above, it
is not presentational-only — it inherits that blocker.

---

## 11. Traceability summary (current tree, `dev @ f6fdf74`)

| Domain | Backend services/models/tests | HTTP surface | Portal UI |
|---|---|---|---|
| Auth / Users / Workspaces / Access | Implemented | Implemented | Existing pages |
| Branches / Geography / Profiles / Property | Implemented | Implemented (Properties/Branches/Profiles routes) | Existing pages |
| Listings | Implemented | **HTTP-complete** (`e2ad98f`) | No Vue pages (verified by tree search) |
| Acquisition (W1) | **Backend-complete** | PROPOSED/BLOCKED | None |
| Viewings (W2) | **Backend-complete** | PROPOSED/BLOCKED (client portal policy gap) | None |
| Leases (W3) | **Backend-complete** | PROPOSED | None |
| Finance (W4) | **Backend-complete** | PROPOSED/BLOCKED (payment reversal decision) | None |
| Maintenance (W5) | **Backend-complete** | PROPOSED | None |
| Chat / Notifications / Files / Operations | Implemented | Implemented | Existing pages |
| Role portals (`/manager` etc.) | — | Not present | Planned |
