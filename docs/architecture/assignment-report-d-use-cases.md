# Assignment Report D — Detailed Use Case Tabulations

**Deliverable:** D. Detailed Use Case Tabulations
**System:** HOUSING_4_RAAJJE
**Date:** 2026-12-16

Each use case gives: name, actors, objective, preconditions, trigger, normal flow, alternative flow, postconditions and business rules. Every use case also carries a status and the code or design evidence.

**Status key:** Implemented · Partially implemented · Planned.

---

## UC-01 — Register as Owner or Client

| Field | Content |
|---|---|
| **Name** | Register as Property Owner or Client |
| **Actors** | Property Owner or Client (primary); System (secondary) |
| **Objective** | Create a user account with the chosen external role and an empty profile so the person can use the workspace. |
| **Preconditions** | Registration is open (`registration_open`). The visitor has no account. |
| **Trigger** | The visitor submits the registration form. |
| **Normal flow** | 1. Visitor chooses account type Owner or Client and enters first name, last name, email and password.<br>2. System validates input and unique email.<br>3. System creates the user account.<br>4. System assigns the matching workspace role through `WorkspaceMembership`.<br>5. System creates an empty `owner_profiles` or `client_profiles` row for the joined workspace.<br>6. System sends welcome notification when enabled and redirects to the landing page. |
| **Alternative flow** | A1. Email already exists → validation error, no account created.<br>A2. Account type missing → default platform role behaviour is used (legacy path).<br>A3. Multi-tenant `create_own` mode → no workspace is attached and no profile row is created; the user completes workspace onboarding at `/onboarding/workspace`.<br>A4. Staff roles cannot be chosen; an invalid account type is rejected by validation. |
| **Postconditions** | User exists; workspace membership and role exist when a workspace was attached; empty profile row exists; welcome notification may be queued. |
| **Business rules** | Only `owner` and `client` are self-registrable. Staff accounts are administrator-provisioned. Profile is workspace-scoped with unique `(workspace_id, user_id)`. If an invitation token for the same email exists, email verification is satisfied by the invitation. |
| **Status** | **Implemented** |
| **Evidence** | `app/Domains/Auth/Actions/CreateNewUser.php`, `app/Domains/Workspaces/Support/WorkspaceMembership.php`, `tests/Feature/Auth/H4rRegistrationTest.php` |

---

## UC-02 — Log in and satisfy mandatory MFA policy

| Field | Content |
|---|---|
| **Name** | Log in with optional or mandatory two-factor authentication |
| **Actors** | Any registered user; System Administrator or Branch Manager (mandatory policy subjects) |
| **Objective** | Authenticate a user and enforce TOTP two-factor confirmation for administrative roles when the policy is on. |
| **Preconditions** | User account exists and is not banned. |
| **Trigger** | User submits email and password on the login page. |
| **Normal flow** | 1. System verifies credentials.<br>2. If the user has confirmed 2FA, system asks for a TOTP or recovery code and verifies it.<br>3. System creates the session and redirects to `/app` landing or the workspace dashboard. |
| **Alternative flow** | A1. Wrong credentials → authentication error, throttling applies.<br>A2. Wrong or expired TOTP code → challenge shown again.<br>A3. Policy `require_2fa_for_admins` is on and user is a super admin or holds `Admin`/`Branch Manager` on any workspace without confirmed 2FA → `EnsureTwoFactorConfirmed` redirects to `/profile`; only profile, password confirmation, 2FA setup, email verification and logout remain reachable.<br>A4. Account banned → access refused by `EnsureUserIsNotBanned`. |
| **Postconditions** | Authenticated session; mandatory-MFA users either have a confirmed device or are held at profile setup. |
| **Business rules** | MFA is TOTP plus recovery codes (Fortify). Mandatory scope is super admin, `Admin`, `Branch Manager`. Staff, Receptionist, Owner and Client are not forced. |
| **Status** | **Implemented** |
| **Evidence** | `config/fortify.php`, `app/Domains/Access/Http/Middleware/EnsureTwoFactorConfirmed.php`, `bootstrap/app.php`, `tests/Feature/Auth/LoginTest.php`, `tests/Feature/Auth/TwoFactorAuthenticationTest.php`, `tests/Feature/Auth/MfaEnforcementTest.php` |

---

## UC-03 — Submit a property registration

| Field | Content |
|---|---|
| **Name** | Owner submits a property for management |
| **Actors** | Property Owner (primary); System (secondary) |
| **Objective** | Let an owner record property details, derive the serving branch and send the registration for staff review. |
| **Preconditions** | User is signed in with an Owner profile in the active workspace. Owner profile is `active`, not soft-deleted, and phone-verified (`phone_verified_at` set). |
| **Trigger** | Owner saves a draft and later presses Submit. |
| **Normal flow** | 1. Owner creates a registration with property type, island, optional local area, address details, room and bathroom count, furnished status, target rent and currency.<br>2. System stores the registration as `draft` and derives the branch from island service coverage (`BranchResolver`).<br>3. Owner submits.<br>4. System re-checks the BR-14 owner eligibility gate and the branch coverage.<br>5. Status becomes `submitted` with `submitted_at`; a history row is appended.<br>6. Registration enters the staff review queue. |
| **Alternative flow** | A1. Owner is not phone-verified or profile is not active → submit refused; registration stays `draft`.<br>A2. Several branches cover the island → staff can select one valid branch; owner flow keeps candidates.<br>A3. Owner withdraws before approval → status `withdrawn` with history row.<br>A4. Validation failure on required fields → errors shown, nothing submitted. |
| **Postconditions** | Registration exists in `submitted` (or remains `draft`/`withdrawn`); history records the transition. |
| **Business rules** | BR-14 phone-verified owner gate on every submit and resubmit. BR-20 branch derived from `branch_service_areas`. BR-07 archived branch refused. One registration converts to at most one property. |
| **Status** | **Implemented** |
| **Evidence** | `PropertyRegistrationController`, `PropertyLifecycle`, `BranchResolver`, `routes/workspace.php`, `docs/phases/phase_03_properties/properties.md` §4, `tests/Feature/Property/PropertyRegistrationLifecycleTest.php`, `PropertyRegistrationEndpointsTest.php` |

---

## UC-04 — Review and approve or reject a property registration

| Field | Content |
|---|---|
| **Name** | Staff reviews a property registration and records a decision |
| **Actors** | Property Specialist / Staff or Branch Manager (primary); Property Owner (notification/outcome); System (secondary) |
| **Objective** | Verify the submission and, on approval, create the property, first unit and ownership atomically. |
| **Preconditions** | Registration is `submitted`. Reviewer holds `verify properties` in the active workspace. |
| **Trigger** | Reviewer opens the registration and selects review, approve, reject or request changes. |
| **Normal flow** | 1. Reviewer takes the registration: `submitted → under_review`; history row appended.<br>2. Reviewer approves.<br>3. System runs one transaction: allocate property code from `workspace_sequences`; create property with derived branch; create first unit `A-1`; create ownership row for submitter at 100 % from approval date; stamp `approved_property_id`; append history row.<br>4. Status is `approved`; property is available for ownership, agreements, media and listing preparation. |
| **Alternative flow** | A1. Reject → reason required; status `rejected`; history row; terminal.<br>A2. Request changes → status `changes_requested`; owner can edit and resubmit, which returns to `submitted` and re-checks BR-14.<br>A3. Failure inside approval transaction (for example code collision) → whole transaction rolls back; sequence value is not consumed; status unchanged.<br>A4. Illegal transition → domain exception mapped to 422.<br>A5. Reviewer lacks permission → 403. |
| **Postconditions** | Approved: registration linked to a property, unit and ownership; history recorded. Rejected: terminal rejection with reason. Changes requested: owner may resubmit. |
| **Business rules** | Approval transaction atomic. `approved_property_id` is UNIQUE. Ownership starts at 100 % for the submitter. Property code uses branch-segmented reference scheme. Registration statuses follow ST-01. |
| **Status** | **Implemented** |
| **Evidence** | `PropertyLifecycle`, `ReferenceAllocator`, `PropertyController`, `tests/Feature/Property/PropertyRegistrationLifecycleTest.php`, `PropertyEndpointsTest.php`, `ReferenceAllocatorTest.php` |

---

## UC-05 — Verify a profile and reveal sensitive owner data

| Field | Content |
|---|---|
| **Name** | Verify owner/client profile and reveal protected data |
| **Actors** | Branch Manager or Admin (primary); Owner or Client (self-service); Staff/Receptionist (basic view only) |
| **Objective** | Activate a verified profile and control access to encrypted identity and payout data. |
| **Preconditions** | Profile exists in the active workspace. Actor holds required permission or is the profile owner. |
| **Trigger** | Actor presses Verify, Suspend/Block, or opens the profile detail. |
| **Normal flow** | 1. Manager submits Verify. `ProfileLifecycle` moves owner `pending → active` (or reinstates from `suspended`) or client `pending/inactive/blocked → active`.<br>2. System stamps `verified_by_user_id`, `verified_at`, and `phone_verified_at` when a phone exists; history is activity-logged.<br>3. On detail view, if actor holds `view owner sensitive data` or is the owner, system decrypts identity and bank fields into a dedicated `sensitive` payload and writes a `sensitive_access` activity entry with actor, subject and fields only.<br>4. Other viewers receive the basic payload without sensitive values. |
| **Alternative flow** | A1. Suspend or block → allowed from documented states only; illegal transition → 422.<br>A2. Duplicate identity number already linked to a different profile in the same workspace → friendly validation error.<br>A3. Profile edit of identity number goes through `IdentityVault`; same number in another workspace is allowed.<br>A4. Delete profile → soft delete; re-create blocked by unique `(workspace_id, user_id)` until restored. |
| **Postconditions** | Profile status changed; verification stamps set; sensitive reveal audited; deleted profile hidden from surfaces but referenced rows intact. |
| **Business rules** | AD-02 sensitive tiers; AD-03 workspace-scoped profiles; AD-05 encrypted identity registry with HMAC blind index; AD-07 soft delete and RESTRICT user FK; BR-16 one identity link per profile. |
| **Status** | **Implemented** |
| **Evidence** | `ProfileLifecycle`, `IdentityVault`, `OwnerProfileController`, `ClientProfileController`, `docs/phases/phase_02_profiles/profiles.md` §2, `tests/Feature/Profiles/*` |

---

## UC-06 — Manage branches and service areas

| Field | Content |
|---|---|
| **Name** | Create or maintain branch offices and their island coverage |
| **Actors** | Admin, Branch Manager or Editor with `manage branches`; any workspace member can view |
| **Objective** | Keep the organisational structure and service coverage accurate for branch derivation and future reporting. |
| **Preconditions** | Module `branch` is enabled. Actor signed in to the workspace. |
| **Trigger** | Actor opens Branches and adds, edits, archives, assigns staff/manager, or edits service areas. |
| **Normal flow** | 1. Actor creates a branch with name and optional address; slug generated and immutable.<br>2. Actor assigns staff and sets a manager (manager must be assigned staff; auto-attached if needed).<br>3. Actor adds island coverage rows via service areas.<br>4. System broadcasts resource change and writes activity log. |
| **Alternative flow** | A1. Duplicate name or slug in workspace → validation error.<br>A2. Archive branch → `is_active = false`; branch stays visible with badge; property branch derivation refuses archived branch.<br>A3. Delete branch → hard delete, staff assignments cascade; UI warns.<br>A4. Actor lacks `manage branches` → 403. |
| **Postconditions** | Branch list and coverage updated; activity logged; other clients refresh through live update. |
| **Business rules** | Branch is workspace-scoped. Slug immutable after create. Archived branch cannot be chosen for new property branch assignment (BR-07). Coverage unique per `(workspace, branch, island)`. |
| **Status** | **Implemented** |
| **Evidence** | `BranchController`, `BranchServiceAreaController`, `routes/workspace.php`, `docs/phases/phase_1/branches.md`, `tests/Feature/Branch/*` |

---

## UC-07 — Publish a property listing

| Field | Content |
|---|---|
| **Name** | Prepare and publish a unit listing |
| **Actors** | Branch Manager (publish); Property Specialist/Staff (prepare); Client (search consumer) |
| **Objective** | Offer one unit to the market only when the property, unit, ownership and owner satisfy the publish gate. |
| **Preconditions** | Property is approved and `active`; unit is `active`; current ownership exists for the listing owner; owner profile is `active`; actor holds `publish listings`. |
| **Trigger** | Publication action on a listing (service call; no UI or route yet). |
| **Normal flow** | 1. Listing exists with `publication_status = draft` and availability `available`.<br>2. Authorised actor calls `ListingLifecycle::publish`.<br>3. Inside a transaction the service checks property, unit, ownership validity dates and owner status.<br>4. On success it sets `published`, `published_at`, `approved_by_user_id` and appends a history row.<br>5. `scopeSearchable` returns the listing while published, available and not expired. |
| **Alternative flow** | A1. Any gate condition fails → publish refused, status unchanged.<br>A2. Suspend with reason or withdraw with reason → corresponding terminal/non-terminal transitions with history.<br>A3. Scheduled expiry sets `expired` without actor; a lapsed `expires_at` is already excluded from search before the scheduler runs.<br>A4. Illegal transition → `InvalidListingTransition` (422 by future controller). |
| **Postconditions** | Listing published or transitioned; history row appended; searchable scope reflects state. |
| **Business rules** | Publication gate has four conditions. `withdrawn` is terminal. `availability_status` is not mass-assignable and has no writer in R3; `reserved` is planned R4, `rented`/`available` planned R6. `pending_approval` has no writer in R3. Listing is workspace-scoped; no branch-level restriction (UD-01). |
| **Status** | **Partially implemented** — schema, service, policy, seeder and tests exist; no route, controller or page (R3-D2). |
| **Evidence** | `app/Domains/Listings/Services/ListingLifecycle.php`, `PropertyListing.php`, `ListingPolicy.php`, `docs/phases/phase_04_listings/listings.md`, `tests/Feature/Listings/*` |

---

## UC-08 — Capture inquiry and match client to listings

| Field | Content |
|---|---|
| **Name** | Capture client inquiry and run preference-based matching |
| **Actors** | Receptionist or Staff (primary); Client (inquiry source); System (match run) |
| **Objective** | Record first contact, route it to the right branch/staff member, and produce traceable matches from the client's structured preferences. |
| **Preconditions** | Client profile exists (or walk-in contact details are captured). Module `acquisition` enabled (planned). |
| **Trigger** | Receptionist records a walk-in or phone inquiry, or a client submits a portal inquiry. |
| **Normal flow** | 1. System creates `client_inquiries` row with source, branch, assignee and optional listing/property/client links.<br>2. Status history records the walk; status transitions follow inquiry lifecycle.<br>3. Staff runs matching: `MatchmakerService` reads client preferences only, creates a `match_runs` header and `property_matches` rows with score and reason JSON.<br>4. Staff contacts the client about suggested matches. |
| **Alternative flow** | A1. Inquiry converted or closed through allowed status transitions; history row each time.<br>A2. Matching failure is recorded as failed run state.<br>A3. Re-run refreshes matches and keeps one row per `(listing, client)`.<br>A4. Invalid or missing criteria → validation error. |
| **Postconditions** | Inquiry recorded and routed; match run and matches persisted; no listing or unit is mutated by matching. |
| **Business rules** | BR-15: sex and date of birth are never matching criteria. Matching never creates a reservation or lease. Inquiry identification invariant per approved design. |
| **Status** | **Planned (R4)** — no code exists. |
| **Evidence** | approved design `docs/database_schema/SCHEMA-RECONCILIATION.md` §4.D; shipped R4 (`docs/phases/*/PHASE-LOG.md`) |

---

## UC-09 — Schedule a viewing and record standardised feedback

| Field | Content |
|---|---|
| **Name** | Schedule, complete viewing and capture feedback |
| **Actors** | Receptionist or Staff (scheduling); Staff (escort and completion); Client (attendee); Owner (sees anonymised summary) |
| **Objective** | Manage property viewings and record structured feedback without exposing client comments to the owner. |
| **Preconditions** | Listing exists; client exists; staff escort available. Module `acquisition` enabled (planned). |
| **Trigger** | Client or staff schedules a viewing; staff marks viewing complete afterwards. |
| **Normal flow** | 1. System creates `viewings` row with future date/time, listing/unit snapshot, client, staff escort and optional inquiry, plus status history.<br>2. Staff confirms; reschedule checks collision for the escort.<br>3. On completion the system records `staff_user_id` and `completed_at`.<br>4. Staff records viewing feedback: interested flag, sentiment, standardised reasons from `viewing_feedback_categories`, staff-only `comments`, and owner-visible `owner_summary`.<br>5. Owner dashboard receives aggregated counts and reason percentages only. |
| **Alternative flow** | A1. Schedule in the past → refused (BR-41).<br>A2. Escort conflict → collision check refuses or requires reschedule.<br>A3. Cancel or no-show → reason required; history row.<br>A4. Receptionist attempts completion or feedback → denied by permission matrix.<br>A5. Feedback below minimum anonymity threshold is suppressed in owner aggregates. |
| **Postconditions** | Viewing status and history updated; feedback stored once per viewing; owner-facing aggregates updated. |
| **Business rules** | BR-41 future scheduling; BR-42 escort rule; BR-44 interested flag; BR-46 feedback rules; owner payload contains summary/counts and never comments or client names. |
| **Status** | **Planned (R5)** — no code exists. |
| **Evidence** | approved design `SCHEMA-RECONCILIATION.md` §4.E; shipped R5 (`docs/phases/*/PHASE-LOG.md`) |

---

## UC-10 — Apply for a rental unit

| Field | Content |
|---|---|
| **Name** | Submit and review a rental application |
| **Actors** | Client (submit); Property Specialist or Branch Manager (review) |
| **Objective** | Capture a formal application for a listing/unit and control how many open applications a client may have. |
| **Preconditions** | Client profile `active`; listing `published` and `available`. Module `acquisition` enabled (planned). |
| **Trigger** | Client submits an application; staff reviews it. |
| **Normal flow** | 1. Client selects listing, offered rent and message; system creates `rental_applications` row and history.<br>2. Staff reviews and moves status through the ST-03 transition set.<br>3. On approval the listing availability becomes `reserved` through `ApplicationLifecycle`.<br>4. On conversion the lease service writes `converted_to_lease`. |
| **Alternative flow** | A1. Client already has an open application for the same unit → friendly 422 (BR-33 partial unique).<br>A2. Offered rent outside allowed bounds → validation error.<br>A3. Reject or withdraw → reason recorded; history row. |
| **Postconditions** | Application exists with status; listing possibly `reserved`; conversion flag only written by lease service later. |
| **Business rules** | BR-33 open-application cap from `app_settings` with partial unique index. One open application per client per unit. Application review lifecycle ST-03. |
| **Status** | **Planned (R4)** — no code exists. |
| **Evidence** | approved design `SCHEMA-RECONCILIATION.md` §4.D; shipped R4 (`docs/phases/*/PHASE-LOG.md`) |

---

## UC-11 — Prepare lease, collect digital signatures and activate

| Field | Content |
|---|---|
| **Name** | Execute a digital lease contract |
| **Actors** | Branch Manager (approve, execute); Staff (prepare); Property Owner and Client (sign); System (generate contract, activate) |
| **Objective** | Produce an approved, versioned digital lease contract with both parties' signatures, log the executing staff ID, date and fixed duration (FR-1), and activate the lease atomically. |
| **Preconditions** | Approved application or staff-created lease draft; owner and client profiles active; actor holds `approve leases` for approval. Module `leases` enabled (planned). |
| **Trigger** | Staff creates/prepares a lease; manager approves; parties sign. |
| **Normal flow** | 1. System creates `leases` row with lease reference, dates, duration, rent, advance, deposit, currency and payment frequency, and `executing_staff_user_id`.<br>2. `ContractGenerator` renders a PDF via the file system, creates `lease_documents` version 1 with terms snapshot and SHA-256 hash.<br>3. Manager approves: `approved_by_user_id/at` set (BR-52); status moves to `awaiting_signatures`.<br>4. Owner and Client sign through typed name or signature file; `lease_signatures` records signer role, method, hash at signing, IP and user agent.<br>5. When both signatures exist on the same final document version, `fully_signed_at` is set.<br>6. Activation transaction: lease `active` with `activated_at`; listing `rented`; `security_deposits` row created; advance and first rent schedules generated.<br>7. Lease timeline and status history show the walk. |
| **Alternative flow** | A1. Edit of a signed/final document is refused; a new version is created and pending signatures are voided.<br>A2. Hash mismatch at signing → rejected.<br>A3. Concurrent signing race → one activation only.<br>A4. Terminate or cancel follows the lease lifecycle; renewal creates a successor lease via `renewed_from_lease_id`.<br>A5. Signature by a party who is not the lease's owner/client → denied by self-service policy. |
| **Postconditions** | Active lease with final dual-signed document, immutable after signing; listing rented; deposit and rent schedules exist; audit history complete. |
| **Business rules** | FR-1 staff ID, date and fixed duration recorded. BR-52 approval gate. BR-54 one live lease per unit (partial unique on PostgreSQL and SQLite). BR-59 renewal successor. BR-85 renewal reminder dedupe. Signature is typed/drawn evidence, not a qualified e-signature certificate. |
| **Status** | **Planned (R6)** — no code exists. |
| **Evidence** | approved design `SCHEMA-RECONCILIATION.md` §4.F; shipped R6 (`docs/phases/*/PHASE-LOG.md`) |

---

## UC-12 — Record rent payment and allocate to schedule

| Field | Content |
|---|---|
| **Name** | Record payment, allocate to rent and recognise owner payout |
| **Actors** | Staff or Receptionist with payment permission (record); Branch Manager (approve payouts); Owner (view payout) |
| **Objective** | Keep an append-only rent ledger, allocate receipts to rent schedules, calculate management fees from the active agreement and produce owner payouts. |
| **Preconditions** | Active lease with rent schedules; actor holds finance permission. Module `finance` enabled (planned). |
| **Trigger** | Client pays; staff records the payment. |
| **Normal flow** | 1. `PaymentRecorder` appends a `payments` row of kind `receipt` with positive amount, receipt number from workspace sequence, branch, client, lease and method.<br>2. `AllocationService` creates `payment_allocations` against open `rent_schedules`; sums cannot exceed payment or schedule amount.<br>3. `FeeCalculator` reads the active management agreement (`fee_type`, `fee_value`) and writes `management_fees` rows with rate snapshot.<br>4. `PayoutCalculator` builds monthly `owner_payouts` with `owner_payout_items` from receipts and fees; totals are asserted.<br>5. Manager approves payout; status history records calculated → approved → paid. |
| **Alternative flow** | A1. Partial payment → allocated partially; month-2 schedule stays open/partially paid.<br>A2. Over-allocation → rejected by transactional caps.<br>A3. Wrong receipt → correction is a new `reversal` or `refund` payment row, never an update or delete.<br>A4. Duplicate external reference → de-duplicated.<br>A5. Deposit movements recorded separately: received, deduction with reason and actor, refund, adjustment; balance derived from transactions. |
| **Postconditions** | Append-only payment rows and allocations exist; schedules' paid state derived; fee and payout rows reconciled; owner sees anonymised ledger details. |
| **Business rules** | NFR-D01 append-only money rows; decimal-only arithmetic; no universal management fee rate; allocation caps on both sides; deposit never mixed with rent receivables; owner statement is rendered from payout and items, not stored twice. |
| **Status** | **Planned (R7)** — no code exists. |
| **Evidence** | approved design `SCHEMA-RECONCILIATION.md` §4.G; shipped R7 (`docs/phases/*/PHASE-LOG.md`) |

---

## UC-13 — Report and resolve maintenance request with alerts

| Field | Content |
|---|---|
| **Name** | Report, resolve and notify a maintenance request |
| **Actors** | Client or Owner (report); Staff or Branch Manager (triage, assign, resolve); System (alerts) |
| **Objective** | Handle maintenance issues with visibility-controlled updates and costs, and send renewal, rent and maintenance alerts by email/SMS (FR-2). |
| **Preconditions** | Property and unit exist; optional lease context; module `maintenance` enabled (planned). |
| **Trigger** | Client or Owner submits a maintenance request. |
| **Normal flow** | 1. System creates `maintenance_requests` row with property, unit, optional lease, reporter user and profile, category and priority.<br>2. Status history records triage and assignment.<br>3. Staff add updates with `is_owner_visible` and `is_client_visible` flags and record costs.<br>4. Resolution closes the request; timeline shows visible updates.<br>5. `DeliveryLogger` records each alert attempt (renewal reminder, payment due, maintenance event) in `notification_delivery_logs`. |
| **Alternative flow** | A1. Internal-only update → excluded from owner and client payloads (BR-82).<br>A2. Cost approval → immutable after approval.<br>A3. Delivery fails → failure reason logged; no message body stored.<br>A4. Alert retry or dedupe uses reminder timestamps (BR-85). |
| **Postconditions** | Request resolved or in progress; visible timeline and costs recorded; delivery log entries for alerts. |
| **Business rules** | Separate owner/client visibility flags. Chat mediation: no direct owner–client thread (planned R8). Alerts required by FR-2 by email and SMS; SMS provider not chosen yet. |
| **Status** | **Planned (R8)** — no code exists. FR-2 partially covered by generic notification infrastructure only. |
| **Evidence** | approved design `SCHEMA-RECONCILIATION.md` §4.H, §4.I; shipped R8 (`docs/phases/phase_08_maintenance/PHASE-LOG.md`); `config/mail-templates.php` for existing generic templates |

---

## UC-14 — Administer platform users, roles and workspaces

| Field | Content |
|---|---|
| **Name** | Manage platform users, workspaces, roles and settings |
| **Actors** | System Administrator (super admin); Workspace Admin for members and module settings |
| **Objective** | Control accounts, workspace membership, roles/permissions, platform settings, modules, email, storage, backups, monitoring and impersonation. |
| **Preconditions** | Actor has `is_super_admin` for `/admin/*`, or workspace `Admin` role for `/w/{workspace}/members`. |
| **Trigger** | Actor opens an admin page or member management page. |
| **Normal flow** | 1. Super admin creates, edits, verifies, bans or unverifies users; assigns roles; resets 2FA; can impersonate with a recorded leave action.<br>2. Super admin manages workspaces, members and workspace roles.<br>3. Super admin manages roles, permissions, app settings, modules, mail settings/layout/templates, storage dashboard, backups, system info and monitoring.<br>4. Workspace admin invites members by email, changes workspace role, removes members, and overrides module features for the workspace. |
| **Alternative flow** | A1. Non-super-admin reaches `/admin` → 403.<br>A2. User deletion blocked when referenced by profiles → friendly message to suspend/anonymise.<br>A3. Deleting a workspace member removes workspace role assignment through `WorkspaceMembership`.<br>A4. Invitation accepted by existing or new user; token verified on landing. |
| **Postconditions** | Accounts, roles and settings updated; activity logged; live resources broadcast. |
| **Business rules** | Super admin is a column flag, not a role. Roles are team-scoped to workspace. Mandatory MFA applies when enabled. Users are banned/anonymised rather than hard-deleted when referenced. |
| **Status** | **Implemented** |
| **Evidence** | `routes/web.php` `/admin/*`, `routes/workspace.php` `/members*`, `app/Domains/Users/Http/Controllers/UserController.php`, `WorkspaceMembersController`, `WorkspaceInvitationController`, `tests/Feature/Admin/*`, `tests/Feature/Workspace/*` |

---

## Traceability summary

| Use case | Assignment area | Status |
|---|---|---|
| UC-01 | Role-specific registration | Implemented |
| UC-02 | Authentication and MFA | Implemented |
| UC-03 | Owner property submission | Implemented |
| UC-04 | Staff verification queue | Implemented |
| UC-05 | Owner/client verification, profile management | Implemented |
| UC-06 | Branch segmentation | Implemented (no branch-level access restriction) |
| UC-07 | Property listing and availability | Partially implemented |
| UC-08 | Receptionist intake, branch matching, matching | Planned R4 |
| UC-09 | Viewings and viewing feedback | Planned R5 |
| UC-10 | Client application, lease terms start | Planned R4 |
| UC-11 | Lease execution, FR-1, digital sign-off, deposit setup, lease timeline | Planned R6 |
| UC-12 | Rent payment, payment method, earnings, FR-2 rent alerts | Planned R7 |
| UC-13 | Maintenance, FR-2 alerts, communication | Planned R8 |
| UC-14 | System administration | Implemented |
