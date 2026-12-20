# HOUSING_4_RAAJJE — Phase 02 · Deliverable 1 of 3
# Master Database Schema Reconciliation

**File:** `phase-02-schema/SCHEMA-RECONCILIATION.md`
**Status:** DESIGN DELIVERABLE — reconciliation only. No repository change is authorised by this document.
**Date:** 2026-12-11
**Code baseline (verified by execution):** branch `phase01-geography` @ `c6fa02d`, working tree clean; base = `origin/dev` tip `c16b7ac` (fetched this session; 3 phase commits ahead of remote, nothing pushed).
**Companion deliverables:** `FINAL-INTEGRATED-SCHEMA.md` (Deliverable 2). The implementation roadmap (Deliverable 3) was superseded by the executed phase logs (`docs/phases/*/PHASE-LOG.md`) and removed from the repository — see `docs/decisions/DECISIONS.md` D-3.

---

## 0. Method and inputs

This reconciliation maps the **approved master business schema** (`database.md`, the "master blueprint", 90 catalogue tables across §2–§15) onto the **actual repository**, entity by entity, before any migration is written. It deliberately does three things the blueprint itself demands (§22): it treats the 90-table count as a *catalogue*, not a build list; it reuses existing infrastructure wherever it demonstrably covers a responsibility; and it records every omission instead of quietly dropping an entity.

Inputs, in authority order:

| # | Input | Role |
|---|---|---|
| 1 | Master blueprint `database.md` v1.0 (uploaded, 2,359 lines, §1–§23) | Approved target scope (§4 A–I list) and per-table reference design |
| 2 | Owner-approved decisions AD-02 / AD-03 / AD-05 / AD-07 (`FINAL-SCHEMA-DESIGN.md` §3) | Binding constraints on identity, profiles, sensitive data, history |
| 3 | Actual repository at `phase01-geography` @ `c6fa02d` | What exists; migrations, models, seeders, tests inspected directly |
| 4 | Precursor design `FINAL-SCHEMA-DESIGN.md` (2026-12-10) | Approved design for the identity layer; partially superseded by Phase 01 geography (§3) |
| 5 | housing4raajje-docs corpus (data-dictionary, physical-schema, domain-model, phase-plan, business rules BR-nn, ADR log) | Documented lean designs for the deferred entities; assignment traceability |
| 6 | Audit reports A–G (`download/audit/`) | Verified defect register (F1–F15), conflict register (C1–C17), open decisions (UD/U register) |
| 7 | Phase logs (`docs/phases/phase_1/branches.md`, `phase_2/roles-and-profiles.md`, `phase_01_geography/geography.md` + PHASE-LOGs) | What was actually built and which blueprint deviations the owner already carries |

**Where three sources disagree** (blueprint vs docs corpus vs precursor), this document states the options, picks one, and justifies it (§5). Nothing is resolved silently.

---

## 1. Repository baseline (verified, this session)

| Check | Evidence |
|---|---|
| Branch / HEAD | `phase01-geography` @ `c6fa02d` ("Phase 01 — phase log"), working tree **clean** |
| Remote | `origin/dev` @ `c16b7ac` (fetch re-run this session — no movement). Local branch is **3 commits ahead** (`fc20cea` test-first red → `94857e9` implementation → `c6fa02d` phase log); nothing pushed; `main` untouched; no rebase/force/reset anywhere |
| Phase stack present in HEAD | Kit (Laravel 13, Fortify, Spatie teams, files, chat, notifications, activity log) → Phase 1 branches (`2026_06_02_*`) → Phase 2 roles/profiles (`2026_06_03_*`) → Phase 01 geography (`2026_06_05_*`) |
| Test baseline at HEAD | Pest **773 passed / 3,026 assertions**; Pint 440 files; PHPStan 0 errors; vue-tsc clean; Vitest 252/252; `migrate:fresh --seed` verified end-to-end (Phase 01 PHASE-LOG §12–13) |
| Seeded geography | 60 countries, 19 atolls, islands Malé/Hulhumalé/Villingili (Kaafu), 6 local areas, 3 branch coverage rows |

### 1.1 Existing business tables (the only H4R-domain tables that exist)

| Table | Actual responsibility (verified from migrations) | Notes |
|---|---|---|
| `branches` | Workspace-scoped operational offices; `name(120)`, `slug(120)` both UNIQUE per workspace, `address` NULL, `is_active`, optional `manager_id` FK→users SET NULL; `unique(workspace_id, id)` **anchor** added Phase 01 | Lean schema deliberately deviates from blueprint §2.1 (`code/phone/email` absent) — deviation registered and adopted |
| `branch_user` | Staff↔branch pivot; composite PK `(branch_id, user_id)`, both FKs CASCADE, timestamps, `index(user_id)` | Blueprint §2.2's `workspace_id/is_primary/assigned_at/ended_at` columns have no consumer — deviation registered |
| `owner_profiles` | Owner identity/contact/payout row, **global** (no `workspace_id`), `user_id` UNIQUE FK **CASCADE**; plaintext `id_number(60)` **globally unique**; `id_type/id_expiry_date`; plaintext `bank_account_number(60)`/`payout_notes(500)`; `index(island)` | Conflicts with AD-03/05/07 — rebuild required (§4.B, §5.2) |
| `client_profiles` | Client contact/demographics/rental-requirement row, **global**; `user_id` UNIQUE FK CASCADE; free-text `preferred_islands`; `max_rent_budget decimal(12,2)`, `currency char(3)`, furnished/min-max bedrooms; **no secondary indexes** | Same conflicts; rebuild required |
| `countries` / `atolls` / `islands` / `local_areas` | Global reference hierarchy `atolls → islands → local_areas`; `unique(atoll_id,name)`, `unique(island_id,name)`; `is_active` retirement flags; `name_dv`/`island_code` NULL by design | Phase 01; **no `workspace_id` by decision** |
| `branch_service_areas` | Branch↔island coverage; composite FK `(workspace_id, branch_id) → branches(workspace_id, id)` + `unique(workspace_id, branch_id, island_id)` | **The house pattern for workspace-safe composite FKs** — reused for every new parent reference |

### 1.2 Existing platform systems that MUST be reused (verified)

| System | Implementation | Consequence for Phase 02 |
|---|---|---|
| Workspace tenancy | `BelongsToWorkspace` global scope + auto-stamp; `ResolveWorkspace` (403 non-members); scope inert on central routes | Every new business table: `workspace_id` FK CASCADE + the trait. Never a new tenancy mechanism |
| RBAC | Spatie **teams** (`model_has_roles.team_id` = workspace); 8 seeded roles (`Admin`, `Editor`, `User`, `Branch Manager`, `Staff`, `Receptionist`, `Owner`, `Client`); `Gate::before` super-admin; `WorkspaceMembership::assignableRoles()` | New permissions extend `RoleAndPermissionSeeder`; roles are data, never new tables |
| Modules | `modules` table + `ModuleSeeder` (idempotent `updateOrCreate`), `module:` route middleware, per-workspace enable flags, morph aliases in `AppServiceProvider` | Each new domain family registers one module row + morph aliases |
| Files | `file_items` polymorphic `FileOwner` contract + `HasFiles`, `EntityFiles` UI, morph map with stable aliases, soft delete + trash, quotas | Property/registration/application/lease/maintenance documents ride `file_items` — no per-entity document tables except lease contracts (§5.11) |
| Chat | `conversations`/`messages`/`conversation_user` (kit-level, no `workspace_id`, `CHAT_ENABLED` off by default) | `property_conversations` is realised as a **backward-compatible extension of `conversations`**, never a competing table (§5.12) |
| Notifications | Laravel `notifications` + `NotificationPreferenceController` + `user_settings` toggles + MJML email templates registry | `notification_preferences` NOT required; delivery-outcome logging is new (§4.I) |
| Audit | `spatie/activitylog` with `workspace_id` column (kit migration + Phase 2 addition); `LogsActivity` on business models | `business_audit_logs`/`record_access_logs` NOT required; sensitive-access events become activity-log entries |
| Settings | `app_settings` (global, Redis-cached) + per-workspace feature columns + `user_settings` JSON | Business knobs (term bounds, fee default, open-application cap) live in `app_settings` keys — no `workspace_settings` table |
| Money/enum conventions | `decimal(12,2)`; `char(3)` currency default `MVR`; enums as `string(n)` + PHP backed enums (no DB CHECKs on SQLite; portable); timestamps nullable | Carried into every table spec (Deliverable 2 §1) |

---

## 2. Existing tables and models → actual responsibilities (blueprint §6.1 requirement)

Complete model inventory verified under `app/Domains/`:

| Domain | Models | Relationships that matter downstream |
|---|---|---|
| `Workspaces` | `Workspace`, `WorkspaceMembership`, `WorkspaceInvitation`, `BelongsToWorkspace` concern, `WorkspaceContext` | Membership + team-scoped roles are the authorization spine |
| `Access` | `Role`, `Permission` (Spatie) | Role names above; permissions added per module |
| `Users` | `User` (2FA columns, `banned_at`, `is_super_admin`, `platform_permissions`; **no soft deletes**), `UserSetting` | Users are banned/anonymised, never hard-deleted by convention |
| `Branches` | `Branch` (`canManageBranches`, `assertBelongs` 404 pattern), `BranchServiceArea` | `branch_user`, `manager_id`, service areas |
| `Geography` | `Country`, `Atoll`, `Island`, `LocalArea` (global, central) | `Island::localAreas()`, `active()` scopes; consumed by properties/preferences |
| `Profiles` | `OwnerProfile` (1:1 user, sensitive `logOnly` exclusions), `ClientProfile` (same) | Rebuilt in Phase R1 (Deliverable 3) |
| `Chat` / `Notifications` / `Files` / `Modules` / `Settings` / `Equipment*` / `Operations` / `Auth` | kit systems | Reused untouched |

**Approved entities that already exist** — see the full status map in §4. Summary: all of group **A** exists and is reusable; `owner_profiles`/`client_profiles` exist but conflict with approved decisions and are rebuilt; everything in groups **C–I** is missing.

---

## 3. Re-baselining the precursor design (geography supersession)

`FINAL-SCHEMA-DESIGN.md` (approved-in-part, owner decisions AD-02/03/05/07) was written **before** Phase 01 geography existed and proposed a `districts`/`client_preferred_districts` layer. The geography implementation changed the ground truth. Dispositions:

| Precursor item | Disposition now |
|---|---|
| `identity_registry` (precursor §6.2) | **Carried forward unchanged** — still missing, still approved (AD-05) |
| `owner_profiles`/`client_profiles` rebuild M4–M8 (workspace scope, status, `phone_verified_at`, soft delete, RESTRICT user FK, encrypted bank fields, composite branch/registry FKs) | **Carried forward unchanged** — still pending implementation; becomes Phase R1 of the roadmap |
| `districts` + `client_preferred_districts` (precursor §6.5/6.6, M3/M9) | **Superseded.** `islands` + `local_areas` are the implemented geography model; a parallel `districts` master would duplicate them. Client preferred-location support becomes pivots onto `islands`/`local_areas` (§5.4). Open decision U4 (district list) becomes U4′ (confirm the seeded island/local-area list is the authoritative preference vocabulary — already seeded and test-covered) |
| M9 `preferred_islands` free-text parse | **Re-targeted**: parse-and-map onto seeded `islands` (Malé/Hulhumalé/Villingili already exist), unmatched values preserved + reported |
| M10 `add_code_to_branches` (U9) | Still pending owner decision; remains optional |
| R1 `BranchAccess` branch authorization (UD-01) | Still pending approval; scheduled in Phase R2 with an explicit approval gate |
| U-register (U1–U20) | Carried forward, updated (§9) |

---

## 4. Approved-entity reconciliation map

Status vocabulary (per the task): **ER** = existing & reusable · **EM** = existing but requires modification · **MR** = missing & required · **NR** = not required because existing infrastructure covers it · **AD** = requires a documented architectural decision (resolved here; flagged for owner where business input is needed). Nothing is omitted.

### 4.A Organization and geography

| Approved entity | Blueprint ref | Status | Decision |
|---|---|---|---|
| `branches` | §2.1 | **ER** | Reused unchanged (lean schema + anchor). Optional `code/phone/email` remain gated on U9 |
| `branch_user` | §2.2 | **ER** | Reused unchanged; composite PK already enforces one active assignment per (branch, user). Blueprint's extra columns stay descoped (registered deviation) |
| `countries` | §3.1 | **ER** | Global reference; consumed by identity registry (`issuing_country_id`) and client nationality |
| `atolls` | §3.2 | **ER** | Global reference |
| `islands` | §3.3 | **ER** | Global reference; FK target for properties, units, preferences, inquiries |
| `local_areas` | §3.4 | **ER** | Global reference; FK target for property/unit address precision and client preferences |
| `branch_service_areas` | §2.5 | **ER** | Feeds automatic branch derivation at registration (blueprint §17.2.5) |
| `staff_profiles` (§2.3) | — | **NR** | `users` + workspace membership + team roles cover employment identity; no documented consumer for employee numbers/job titles. Descope recorded; additive later if HR data is required |
| `branch_operating_hours` (§2.4) | — | **NR** | No consumer in any workflow, dashboard or role spec (Phase 01 deviation register already flagged). Descope recorded |
| `workspace_settings` (§15.2) | — | **NR** | Blueprint itself says "use the existing workspace settings implementation if one exists". `app_settings` (global, single-workspace production per ADR-002) + per-workspace feature columns + config defaults cover the business knobs; a key-value table would duplicate them |
| `workspace_sequences` (§15.1) | — | **MR** (supporting) | Concurrency-safe generation of `property/application/lease/payment/payout` reference numbers. A `max+1` service would recreate exactly the race the Phase 1 slug-race lesson warns about; the unique-per-type counter table is the cheap, correct fix. Added as infrastructure (Deliverable 2 §2.1.1) |

### 4.B Identity and external profiles

| Approved entity | Blueprint ref | Status | Decision |
|---|---|---|---|
| `identity_registry` | §4.1 / precursor §6.2 | **MR** | Built exactly per precursor §6.2 (AD-05): workspace-scoped canonical record, encrypted value + separately keyed HMAC blind index, `UNIQUE(workspace_id, document_type, id_hash)`, `(workspace_id, id)` anchor. Adds `issuing_country_id → countries` (nullable) using Phase 01 geography |
| `owner_profiles` | §4.2 | **EM** | Rebuild per precursor §6.3 + M4–M8: gains `workspace_id`, `branch_id`, `identity_registry_id`, `status`, `phone_verified_at`, `verified_by_user_id`, `verified_at`, `deleted_at`; `user_id` FK CASCADE→**RESTRICT**; `UNIQUE(workspace_id, user_id)`; bank fields encrypted; `id_type/id_number/id_expiry_date` **dropped** (moved to registry) after verified backfill |
| `client_profiles` | §4.3 | **EM** | Same treatment + `managed_by_user_id` (AR-33). Free-text `preferred_islands` retained until the preference pivot backfill, then dropped (R1 migration set, Deliverable 2 §13) |
| `client_preferences` | §6.4 | **MR** | Structured preference record (one default + optional named saved searches): bedrooms range, budget range, currency, furnished preference, preferred lease months, `is_default`. Existing profile-level requirement columns (`min/max_bedrooms`, `furnished`, `max_rent_budget`, `currency`) are **retained** on the profile and backfilled into the default preference row; profile columns become a display snapshot (no destructive churn; removal = new owner decision U21) |
| `client_preferred_locations` | §6.5–6.6 | **MR (as two explicit pivots)** | Realised as `client_preferred_islands` + `client_preferred_local_areas` — explicit composite FKs onto the Phase 01 geography instead of one polymorphic table (rationale §5.4) |
| `client_preferred_property_types` (§6.6) | — | **MR** (supporting) | Matching engine input; `property_types` is approved in group C, so the pivot is required for type-based matching |
| `profile_addresses` (§4.4) / `profile_contacts` (§4.5) | — | **NR** | Profile rows carry primary contact/address; extra historical addresses/contacts have no workflow consumer in the role specs or dashboards. Additive later if required |
| `profile_verifications` + `profile_verification_documents` (§4.6–4.7) | — | **NR** | AD-03 puts verification state on the profile (`status`, `phone_verified_at`, `verified_by/at`). Verification documents ride `file_items` via new morph aliases `owner_profile`/`client_profile`. A multi-attempt verification workflow is not documented anywhere |
| `profile_status_history` (§4.8) | — | **NR** | Profile status changes are activity-logged (kit pattern, `LogsActivity`); a dedicated history table adds no queryable value until a workflow consumes it |

### 4.C Property management

| Approved entity | Blueprint ref | Status | Decision |
|---|---|---|---|
| `property_types` | §5.1 | **MR** | Global reference (`code` unique); seed `apartment`, `flat`, `house`, `commercial_unit` |
| `property_registrations` | §5.2 | **MR** | Submission workflow distinct from approved property; island + optional local-area FKs; lifecycle `draft→submitted→under_review→changes_requested→approved/rejected/withdrawn`; `approved_property_id` nullable FK→properties, **UNIQUE** (one conversion per registration). Supporting `property_registration_history` included (blueprint §5.4) |
| `properties` | §5.5 | **MR** | Approved physical record; geography FKs `island_id` (NOT NULL) + `local_area_id` (NULL); `branch_id` NOT NULL derived from `branch_service_areas` at approval, staff-adjustable; `unique(workspace_id, property_code)`; `(workspace_id, id)` anchor; soft delete. **No `owner_profile_id` column** — ownership is the `property_ownerships` history (§5.10) |
| `property_units` | §5.6 | **MR** | Rentable unit; composite FK `(workspace_id, property_id) → properties(workspace_id, id)`; `unique(workspace_id, property_id, unit_code)`; `operational_status` (condition) deliberately distinct from listing availability and occupancy |
| `property_ownerships` | §5.7 | **MR** | Ownership history + multi-owner (`ownership_percentage`, `valid_from/until`, `verification_status`); RESTRICT FKs. Resolves the docs corpus' single-owner model — the approved scope explicitly requires history and multi-owner support (U15 closed) |
| `property_management_agreements` | §5.8 | **MR** | The authority + fee-terms source (`fee_type`, `fee_value`) that `management_fees` must honour ("do not assume a universal commission"). Mandating owner via `owner_profile_id`; blueprint §5.9 parties pivot descoped until a multi-party mandate is required (additive) |
| `property_listings` | §6.1 | **MR** | Per-unit advertisement, separate from property record and unit status: `publication_status` × `availability_status` × `available_from`; `unique(workspace_id, listing_reference)`; composite FKs to property/unit/owner/branch. Supporting `listing_status_history` included |
| `property_media` | §5.13 | **MR** | Property gallery metadata (`file_item_id` FK, caption, display order, `is_primary`) — metadata that `file_items` cannot express |
| `property_amenities` + `property_amenity` + `unit_amenity` (§5.10–5.12) | — | **NR** | No documented requirement (assignment, role specs and dashboards never mention amenities; matching inputs are rent/bedrooms/furnishing/type/location). Descope recorded; additive later without structural impact |
| `property_documents` (§5.14) | — | **NR** | Ownership/verification documents ride `file_items` (morph alias `property`); expiry/verification metadata via `file_items.metadata` JSON |
| `property_registration_documents` (§5.3) | — | **NR** | Same: `file_items` morph alias `property_registration` |
| `property_branch_assignments` (§5.15) | — | **NR** | Properties carry `branch_id`; re-assignments are activity-logged. An assignment-history table has no consumer |

### 4.D Client acquisition and matching

| Approved entity | Blueprint ref | Status | Decision |
|---|---|---|---|
| `client_inquiries` | §6.9 + docs §8.3 | **MR** | One table covering both documented shapes: listing-scoped portal inquiries (`listing_id`/`property_id`/`client_profile_id`, nullable) **and** receptionist walk-ins (`contact_name/phone/email`, `source phone|walk_in|web|other`); branch + assignee + `inquiry_status_history` (§6.10). Rationale §5.7 |
| `rental_applications` | §8.1 + docs §5.5 | **MR** | Blueprint shape (listing + unit + branch + assigned staff + offered rent) + docs additions (`source`, `message`, BR-33 partial unique: one open application per client per **unit**), `application_status_history` (§8.4). `application_documents` → `file_items`; `application_reviews` (§8.3) → NR: single-reviewer lifecycle (`reviewed_by/at`, `decision_reason`) + status history covers the documented workflow |
| `match_runs` | — (task adds it) | **MR** | Header row per matching execution (manual or queued): trigger, source, preference snapshot reference, counts, status. Makes matching results traceable as runs, per the task's requirement |
| `property_matches` | §6.11 + docs §5.6 | **MR** | Per-match result: `match_run_id` nullable (manual staff matches), `listing_id` + snapshot `property_unit_id`, `match_score decimal(5,2)`, `match_reason` JSON (explanatory only), `status suggested→contacted→dismissed→converted`, `unique(listing_id, client_profile_id)`. Matching never creates reservations or leases |

### 4.E Viewings

| Approved entity | Blueprint ref | Status | Decision |
|---|---|---|---|
| `viewings` | §7.1 | **MR** | Listing-based scheduling with `property_id`/`property_unit_id` snapshot columns (viewing history must survive listing withdrawal); `staff_user_id` escort; optional `inquiry_id`; statuses per blueprint §19 (`scheduled…rescheduled`); `viewing_status_history` (§7.4) |
| `feedback_categories` | §7.2 + docs §5.1 | **MR** as `viewing_feedback_categories` | Global reference (`code`, `label`, `category` for chart grouping, `display_order`, `is_active`); seeded PRICE_HIGH/LOCATION_FAR/ROOM_SIZE/CONDITION/FURNISHING/OTHER + positive codes from docs; configurable rows, not hardcoded enums |
| `viewing_feedback` | §7.3 + docs §5.3 | **MR** | One record per viewing (`UNIQUE(viewing_id)`); privacy by construction: `comments` (verbatim, staff-only) is a different column from `owner_summary` (staff-written anonymised, owner-visible) — replaces the blueprint's per-row `owner_visible` flag; plus `interested` boolean (BR-44) and `sentiment` |
| `viewing_feedback_reasons` | docs §5.4 | **MR** | Pivot `(viewing_feedback_id, feedback_category_id)` — multiple standardised reasons per feedback, powering the owner dashboard's rejection-reason percentages |

### 4.F Leases and contractual records

| Approved entity | Blueprint ref | Status | Decision |
|---|---|---|---|
| `leases` | §9.1 + docs §6.1 | **MR** | Blueprint financial shape (dates, duration, monthly rent, advance, deposit, currency, payment frequency) + docs' governance additions (`approved_by_user_id/at` — BR-52, `renewed_from_lease_id` self-FK — BR-59, `renewal_reminder_sent_at` — BR-85); principal owner/client + `executing_staff_user_id`; application link nullable; `UNIQUE(workspace_id, lease_reference)`; **partial unique: one live lease per unit** (BR-54, dual-engine pattern); `lease_status_history` (§9.5) |
| `lease_parties` | §9.2 | **MR** | Co-tenants/guarantors; exactly-one-of `owner_profile_id`/`client_profile_id`; workspace-safe composite FKs to both profile anchors |
| `lease_documents` | §9.3 + docs §6.2 | **MR** | Versioned contractual records: `document_version`, `terms_snapshot` JSON (exact agreed terms), `file_item_id` → generated/signed PDF, `document_hash char(64)`, `is_final`. Merges docs' `lease_versions` semantics into the approved entity — signed versions immutable, never overwritten |
| `lease_signatures` | §9.4 + docs §6.3 | **MR** | Evidence record per signer: `lease_document_id` FK, signer identity (user + profile pair), `signer_role owner|client`, method, typed name / signature file, `document_hash_at_signing`, IP/UA, `UNIQUE(lease_document_id, signer_role)`; activation requires both signatures on the **same** final document version |
| `lease_renewals` (§9.6) | — | **NR** | Renewal = reminder timestamp + successor lease via `renewed_from_lease_id`; offer/negotiation tracking is not a documented requirement. Blueprint §9.6 is pre-designed and additive if the owner later wants offer states |

### 4.G Financial management

| Approved entity | Blueprint ref | Status | Decision |
|---|---|---|---|
| `rent_schedules` | §10.2 (`rent_charges`) + docs §7.1 | **MR** | Expected-receivable rows per lease: `type monthly_rent|advance_rent|other`, period, due date, amount, `voided_at/void_reason` (void, never delete); paid/overdue **derived**, never stored; `unique(lease_id, type, period_start)`; indexes `(workspace_id, due_date)`, `(due_date, voided_at)` |
| `payments` | §10.5 + docs §7.2 | **MR** | **Immutable money-in ledger** (NFR-D01): `kind receipt|refund|reversal`, always-positive amount, `reverses_payment_id` self-FK, `receipt_number` UNIQUE per workspace (absorbs blueprint §10.8 `receipts`), external reference, branch, client, lease nullable, method string, proof via `file_items`. No mutable status column — the blueprint's §19 payment states are realised as row kinds; corrections are new rows. Rationale §5.9 |
| `payment_allocations` | §10.6 | **MR** | Payment↔rent-schedule many-to-many with `allocated_amount`; allocation-level soft reversal (`reversed_at/by/reason`) so corrections stay traceable; service-enforced sum-of-active ≤ payment amount |
| `security_deposits` | §10.10 | **MR** | One per lease (`UNIQUE(lease_id)`); required/received/refunded totals maintained by service from transactions; never mixed with rent receivables |
| `deposit_transactions` | §10.11 | **MR** | Append-only movements `received|deduction|refund|adjustment`; `payment_id` nullable FK for received/refund rows; deductions require reason + actor; balance always derived |
| `management_fees` | §11.2 (`management_fee_records`) | **MR** | Fee rows per lease/period with `fee_type`, `fee_rate decimal(7,4)` snapshot, `fee_amount`; rule source = `property_management_agreements.fee_type/fee_value`; links `rent_schedule_id` (nullable) |
| `owner_payouts` | §11.5 | **MR** | Per lease per period month (`unique(lease_id, period_month)`); header totals (gross rent, fee, other deductions, net) + `status calculated→approved→paid|void`; `owner_payout_status_history` (§11.6) |
| `owner_payout_items` | §11.4 (`owner_statement_items`) | **MR** | Traceable line items: `item_type` + exactly-one-of `payment_id` / `management_fee_id` (explicit FKs, no polymorphism); replaces blueprint's `owner_statements`/`owner_statement_items` pair (statement PDF is generated output, not a table) — §5.9 |
| `owner_statements` + `owner_statement_items` (§11.3–11.4) | — | **NR (merged)** | The statement is a rendering of `owner_payouts` + items; storing a second aggregate duplicates the ledger and invites drift |
| `owner_payout_accounts` (§11.1) | — | **NR** | Payout instructions live on `owner_profiles` (encrypted per AD-02/AD-03, already owner-approved); multiple accounts per owner is a new requirement if it ever arrives (additive table, pre-shaped by the blueprint) |
| `invoices` + `invoice_items` (§10.3–10.4) | — | **NR** | Not in the approved scope; allocations target `rent_schedules` directly. A formal invoice document layer has no consumer in the assignment or role specs; additive later if the business wants issued invoices |
| `receipts` (§10.8) | — | **NR (merged)** | `payments.receipt_number` (UNIQUE per workspace) is the receipt; a separate evidence table duplicates the payment row |
| `refunds` (§10.9) | — | **NR (merged)** | Rent refunds = `payments` rows with `kind='refund'` pointing at the original; deposit refunds = `deposit_transactions` type `refund`. One ledger, no second table to keep consistent |
| `payment_methods` (§10.1) | — | **NR** | Docs pattern retained: `payments.method` string enum validated in FormRequests (kit convention F12); a master table adds a CRUD surface nobody asked for |
| `payment_status_history` (§10.7) | — | **NR** | Payments are immutable; reversals/refunds are rows, not status transitions |

### 4.H Maintenance

| Approved entity | Blueprint ref | Status | Decision |
|---|---|---|---|
| `maintenance_requests` | §12.2 + docs §8.1 | **MR** | Property + unit + optional lease context; reporter = user + optional owner/client profile; `category` string enum (docs pattern — blueprint's `maintenance_categories` master table descoped, no consumer), priority, status lifecycle per blueprint §19, assignee; `maintenance_status_history` (§12.6) |
| `maintenance_updates` | §12.3 + docs §8.2 | **MR** | Timeline rows: `update_type`, body, `from_status`/`to_status`, **separate** `is_owner_visible`/`is_client_visible` flags (request can be raised by either side) |
| `maintenance_costs` | §12.5 | **MR** | Cost rows per request: description, amount, currency, recorder, optional approver; responsibility follows the lease/property context (no separate charge table until a billing requirement exists — additive) |
| `maintenance_documents` (§12.4) | — | **NR** | `file_items` morph alias `maintenance_request` |
| `maintenance_categories` (§12.1) | — | **NR** | `category` string enum on requests (docs pattern, portable); master table adds admin surface with no consumer |

### 4.I Communication, notifications, auditing

| Approved entity | Blueprint ref | Status | Decision |
|---|---|---|---|
| `property_conversations` | §13.1 + docs §1.2 | **EM** (existing `conversations` extended) | Additive columns on the kit's `conversations`: `kind internal|mediated` (default `internal` — existing rows unchanged), `context_type/context_id` (nullable, indexed pair; aliases `property|application|lease|maintenance`), `workspace_id` (nullable FK — NULL for kit personal chats), `branch_id` (nullable, SET NULL). Access checks combine membership + context participation; owners/clients never discover each other as staff. **No new table** — the reuse mandate is explicit in both blueprint and task |
| `notification_preferences` (§13.2) | — | **NR** | Existing `NotificationPreferenceController` + `user_settings` toggles + per-channel defaults already cover it (verified: `tests/Feature/NotificationPreferenceTest.php`) |
| `notification_delivery_logs` | §13.3 | **MR** | New: per-attempt delivery outcomes (channel, recipient reference, provider reference, status, attempted/delivered, failure reason) for SMS/email auditability; no message bodies |
| `scheduled_notifications` (§13.4) | — | **NR** | Laravel scheduler + queued jobs + dedupe timestamps (`leases.renewal_reminder_sent_at`) cover the documented reminders (renewal, payment, maintenance); a durable scheduling table has no current consumer |
| `business_audit_logs` (§14.1) | — | **NR** | Existing `spatie/activitylog` (workspace-scoped, `LogsActivity` on business models) is the audit trail; append-only from the application; enriched per domain as modules ship |
| `record_access_logs` (§14.2) | — | **NR (merged)** | Sensitive-record reveals are written as activity-log entries under log name `sensitive_access` (actor, subject, reason) — same data, one storage system |

**Reconciliation totals:** 46 new tables + 1 existing-table extension (`conversations`) + 2 table rebuilds (`owner_profiles`, `client_profiles`) + 0 tenancy/RBAC changes. Every one of the ~90 blueprint catalogue rows is accounted for above or in the full mapping table in Deliverable 2 §15.

---

## 5. Design conflicts and resolutions

Each conflict: the tension, the options considered, the decision, and why. (Decisions marked **[GATED]** need owner input before their phase starts; none block the schema design itself.)

### 5.1 Property model: `properties` + `property_units` vs the docs' one-property-one-apartment
- **Tension:** master blueprint (and the approved §4.C list) model buildings with rentable units; the docs corpus flattened this (a "property" *is* the apartment) to keep the assignment demo simple.
- **Options:** (a) adopt units now; (b) adopt the flat model and retrofit units later; (c) units optional.
- **Decision:** **(a)** — `properties` = approved physical record, `property_units` = rentable units; a standalone apartment is one property with exactly one unit, created atomically from the approved registration.
- **Why:** the approved scope names both entities and the task explicitly requires "A property may contain multiple rentable units", with distinct status/condition/availability/occupancy. Retrofitting units later would rewrite leases, viewings, applications and maintenance — the most expensive possible path. The flat model's ergonomics are preserved: registration creates property+unit in one transaction, and every UI speaks of "the unit" for single-unit properties.

### 5.2 Profile tenancy: global rows vs workspace-scoped profiles
- **Decision:** workspace-scoped, exactly per approved AD-03/AD-05/AD-07 and precursor M4–M8 (§4.B). The current Phase 2 implementation (global rows, plaintext global-unique `id_number`, CASCADE user FK) is the thing being fixed; audit F1/F2/F4/F9/F10 documents the defects. No re-litigation — the decisions are approved.

### 5.3 Geography: use `islands`/`local_areas` everywhere; retire the `districts` proposal
- **Decision:** properties, units, registrations, inquiries, preferences and branch derivation all reference the Phase 01 geography. `districts`/`client_preferred_districts` are dropped (precursor supersession, §3). "Do not replace them with a generic `locations` table" is honoured literally.
- **Consequence:** BR-20 (property branch derived from location) is implemented as: registration pins `island_id` (+ optional `local_area_id`) → at approval, `branch_id` = branch covering that island via `branch_service_areas`, staff-adjustable, with `unique(workspace_id, branch_id, island_id)` guaranteeing a deterministic default when exactly one branch covers the island.

### 5.4 `client_preferred_locations`: one polymorphic pivot vs explicit pivots
- **Tension:** the approved entity name is singular; the geography model has two levels (island, local area).
- **Options:** (a) `client_preferred_locations(location_type, location_id)`; (b) two explicit pivots.
- **Decision:** **(b)** — `client_preferred_islands` + `client_preferred_local_areas`, both with composite workspace-safe FKs and composite PKs.
- **Why:** the task forbids "unnecessary polymorphic relationships where explicit relationships are clearer and safer". Explicit pivots give real FKs (a preference can never point at a deleted/non-geographic row), keep the matching engine's joins simple, and mirror the blueprint's own §6.5/6.6 shape. The approved *entity* is delivered; only its physical realisation is two tables — recorded in the mapping.

### 5.5 Client requirements: profile columns vs `client_preferences`
- **Tension:** Phase 2 put rental requirements on `client_profiles`; blueprint §6.4 wants a preferences table (with saved searches).
- **Options:** (a) move fields, drop profile columns; (b) keep both (profile = snapshot, preferences = structured source of truth); (c) preferences only as extra saved searches.
- **Decision:** **(b)** — create `client_preferences` + location/type pivots; backfill one `is_default` row per client from the profile columns; retain profile columns as a read-model snapshot. Removal of the profile columns becomes a tracked owner decision (U21) rather than another destructive migration in the same phase.
- **Why:** honours "existing implementation must be preserved" and "do not silently change existing profile tenancy decisions" while still delivering the approved entities; the matching engine reads `client_preferences` only, so there is one source of truth for matching.

### 5.6 Payment model: mutable status vs immutable ledger
- **Tension:** blueprint §10.5 gives payments a `status` (§19 vocabulary: pending/confirmed/reversed/…); docs corpus §7.2 makes payments append-only with `kind receipt|refund|reversal` (NFR-D01, ADR-009 no-gateway).
- **Options:** (a) mutable status + history table; (b) immutable ledger rows.
- **Decision:** **(b)** — payments never update or delete; corrections/refunds/reversals are new rows referencing the original (`reverses_payment_id`); receipt number is on the row.
- **Why:** the task's historical-integrity principle ("payments, allocations, refunds and deposits must not be cascade-deleted"; "payment reconciliation") is stronger under an append-only ledger; auditability needs no history table because every state change *is* a row; and the docs pattern is already the project's tested convention. The blueprint's status vocabulary remains available as derived state (a payment is "reversed" iff a reversal row references it).

### 5.7 Inquiries: portal-shaped vs receptionist-shaped
- **Decision:** one `client_inquiries` table with optional `listing_id`/`property_id`/`client_profile_id` **plus** walk-in contact fields and `source`. Portal inquiries set the FKs; walk-ins set the contact fields; the invariant "identifiable either by profile or by contact channel" is validated in FormRequests. Keeps receptionist triage (AR-32) and portal inquiries in one queue — which is exactly how the receptionist dashboard consumes them.

### 5.8 Lease documents: `lease_documents` vs docs' `lease_versions`
- **Decision:** the approved entity `lease_documents` absorbs `lease_versions`: it carries `document_version`, `terms_snapshot` JSON, `file_item_id`, `document_hash`, `is_final`. Signatures reference the document row they signed; a re-generated contract = a new version row; signed rows are immutable (hash + RESTRICT FKs). Renewals create a successor lease (`renewed_from_lease_id`) with its own document chain.

### 5.9 Financial simplifications (invoices, receipts, refunds, methods, statements, payout accounts)
- **Decision:** all six descoped/merged (§4.G) with per-item rationale. Common justification: none appears in the approved §4 list; each has a concrete existing carrier (`rent_schedules`, `payments.*`, `owner_payouts`/`owner_payout_items`, `owner_profiles` payout block); each is additively re-introducable without touching the core ledger. This is the blueprint's own §22 rule applied honestly.

### 5.10 Ownership: history table vs `properties.owner_profile_id`
- **Decision:** `property_ownerships` is authoritative (validity-dated rows, percentages, verification status); `properties` carries **no** owner column. Consumers derive "current owner(s)" via `valid_until IS NULL`. Leases snapshot the owner at signing onto `leases.owner_profile_id` (history-safe by construction). This resolves U15 (multi-owner) in the direction the approved scope requires and keeps ownership audit-proof.

### 5.11 Documents & media: per-entity tables vs the kit `file_items`
- **Decision:** everything except `lease_documents` (contractual metadata) and `property_media` (gallery metadata approved explicitly) rides `file_items` via new morph aliases (`property`, `property_registration`, `rental_application`, `maintenance_request`, `payment`…). Each alias implements `FileOwner` and delegates to the owning model's policy, per the kit's Equipment reference pattern. This is what "reuse existing file management" means concretely, and it avoids six near-identical document tables.

### 5.12 Conversations: new table vs extension
- **Decision:** extension (§4.I). Additive nullable columns; existing kit chats keep NULLs and behave exactly as today; mediated business threads set `kind='mediated'` + context + workspace/branch. Access policy: participants ∪ staff-with-branch-authority; internal notes stay in `maintenance_updates`/activity log, not in client-visible threads. The blueprint's and the task's reuse mandate are explicit; a parallel `property_conversations` table would fork the messaging stack (attachments, realtime, unread counts) for zero gain.

### 5.13 Reference generation: sequences table vs app-layer generator
- **Decision:** `workspace_sequences` (§4.A). Every reference column (`property_code`, `listing_reference`, `application_reference`, `lease_reference`, `receipt_number`, `payout_reference`…) is `UNIQUE(workspace_id, …)`; the counter table gives race-free allocation with a single locked `UPDATE` transaction, in both PostgreSQL and SQLite.

### 5.14 Branch-level authorization (R1, UD-01) — **[GATED]**
- Carried from the precursor unchanged: `manager_id` single source + `BranchAccess::branchIdsFor()` + `scopeVisibleTo` + policies. Schema prerequisite (composite branch FKs + `branch_id` columns) is part of this design; the code lands in Phase R2 **only if UD-01 is approved**. Until then branch scoping remains workspace-level (current shipped behaviour).

### 5.15 Status vocabularies: blueprint §19 vs docs ST-transitions
- **Decision:** blueprint §19 values (approved master), mapped per entity in Deliverable 2 §12; docs-only values (`requested` viewing, `converted` application) map onto blueprint values (`scheduled`, `converted_to_lease`). Lifecycle transitions are enforced by named domain services; illegal transitions throw domain exceptions → 422 (working-agreement rule 5). History tables record every transition.

---

## 6. Dependency graph and implementation order

Derived from the inspected schema (geography and profiles exist; everything downstream hangs off units and profiles), not copied from the task's example:

```mermaid
flowchart TD
    GEO["Phase 01 Geography + branches (DONE)"] --> R1["R1 Identity & profiles<br/>identity_registry · profile rebuilds<br/>client_preferences + pivots"]
    R1 --> R2["R2 Property foundation<br/>property_types · workspace_sequences<br/>registrations → properties → units<br/>ownerships · agreements · media"]
    R2 --> R3["R3 Listings & availability"]
    R2 --> R8B["R8 Maintenance (property/unit FKs)"]
    R3 --> R4["R4 Client acquisition<br/>inquiries · match_runs/matches · applications"]
    R3 --> R5["R5 Viewings & feedback"]
    R4 --> R6["R6 Leases & contracts<br/>parties · documents · signatures"]
    R5 --> R6
    R6 --> R7["R7 Financial management<br/>rent_schedules → payments → allocations<br/>deposits · fees · payouts"]
    R6 --> R8A["R8 Communication integration<br/>conversations extension · delivery logs"]
    R7 --> R9["R9 Final integrity & integration validation"]
    R8A --> R9
    R8B --> R9
```

Key ordering facts: preferences need only profiles + geography (R1); maintenance needs properties/units (R2) and optionally leases (R6) — scheduled after finance only to keep lease context available; delivery logs land with the first phase that emits business notifications (R8); every phase ends with its demo seeder so the integrated `DatabaseSeeder` grows coherently (Deliverable 3 §5).

## 7. Tenancy and authorization implications (summary; full design in Deliverable 2 §11)

1. **Workspace rows everywhere.** Every new business table carries `workspace_id` FK CASCADE + `BelongsToWorkspace`. Global reference tables (`countries`, `atolls`, `islands`, `local_areas`, `property_types`, `viewing_feedback_categories`) carry none — mirroring the Phase 01 decision.
2. **Workspace consistency is a database invariant.** The `branch_service_areas` pattern generalises: every workspace-owned table that is referenced by another workspace-owned table gets the `unique(workspace_id, id)` anchor, and children reference parents via composite FKs `(workspace_id, parent_id) → parent(workspace_id, id)`. A child row physically cannot point at another workspace's property, unit, listing, profile, lease or payment.
3. **Branch scoping** rides `branch_id` columns (NOT NULL where the entity is branch-owned from birth — properties, listings, viewings, applications, leases, payments, maintenance, payouts; nullable where derived later — registrations) with composite FKs; visibility uses the R1 `visibleTo` pattern **[GATED UD-01]**.
4. **External parties are not staff.** Owner/Client capabilities ride profile ownership (`profile.user_id = auth id`) + dedicated permissions; branch staff pickers, member lists and mediated conversations filter by workspace membership and staff roles (BR-06).
5. **Sensitive data** (identity numbers, bank details) stays encrypted + blind-indexed per AD-02/AD-05, masked by default, reveal-permission gated, excluded from logs — design carried verbatim from the precursor (Deliverable 2 §12).

## 8. Seed-data dependencies (integrated development dataset)

Order (each idempotent, prerequisite-guarded, like the existing `BranchServiceAreaSeeder`):

```
RoleAndPermissionSeeder → WorkspaceSeeder → UserSeeder → EmailTemplateSeeder
→ ModuleSeeder (+ new module rows per phase)
→ GeographySeeder → BranchSeeder → BranchServiceAreaSeeder        (existing)
→ PropertyTypeSeeder · ViewingFeedbackCategorySeeder               (R2 / R5 reference data)
→ ProfileDemoSeeder        (R1: staff, owners, clients, identities, preferences)
→ PropertyDemoSeeder       (R2: registrations → properties/units → ownerships → agreement)
→ ListingDemoSeeder        (R3)
→ AcquisitionDemoSeeder    (R4: inquiries → matches → application)
→ ViewingDemoSeeder        (R5)
→ LeaseDemoSeeder          (R6: lease → documents → signatures → activation)
→ FinanceDemoSeeder        (R7: schedules → payments → allocations → deposit → fee → payout)
→ MaintenanceDemoSeeder    (R8)
```

No fictional production data, no real personal data; identity demo rows use synthetic numbers through the same encryption service as production code. The chain composes into a single coherent walkthrough dataset (owner onboarding → payout) — Deliverable 3 §5.

## 9. Risks, assumptions and unresolved business decisions

### 9.1 Updated open-decision register (carries precursor U1–U20; changes marked)

| # | Decision | Change from precursor |
|---|---|---|
| U1 | Client `sex` collection (BR-15) | unchanged — column withheld; additive later |
| U2 | Client minimum-age rule | unchanged |
| U3 | MFA scope | unchanged |
| U4′ | Confirm seeded islands/local areas as the authoritative preference/coverage vocabulary | **supersedes U4 (district list)** — geography now supplies the data |
| U5 | Management-fee model (rate source = agreement `fee_type/fee_value`; no universal %) | unchanged; schema now carries the agreement terms |
| U6 | Registration UX / capture fields | unchanged |
| U7′ | `preferred_islands` parse maps onto seeded `islands` (not districts) | **re-targeted** |
| U8 | Role naming / Editor's `manage branches` / seeder idempotency | unchanged |
| U9 | Branch `code/phone/email` columns | unchanged (optional M10) |
| U10 | Client identity-document capture timing | unchanged — registry structure ready |
| U11 | Client sensitive-field tier (DOB exposure) | unchanged |
| U12 | Phone-verification mechanism | unchanged |
| U13/U16 | Retention, legal basis, erasure authority | unchanged |
| U14 | Prototype descope list (marketplace, tickets, sentiment…) | unchanged; amenity/saved-property descopes join this list |
| U15 | Multi-owner properties | **CLOSED** — approved scope requires `property_ownerships` history + multiple owners (§5.10) |
| U17 | Confirm database state (dev-only seeded data) before migrations run | unchanged — execution precondition for the R1 rebuild |
| U18 | PC register remainder | unchanged |
| U19 | Git history reconciliation | unchanged |
| U20 | Equipment demo disable | unchanged |
| **U21** | **Remove legacy rental-requirement columns from `client_profiles` after `client_preferences` is proven** | **new** (§5.5) |
| **U22** | **`identity_registry.issuing_country_id`: populate now (nullable) — confirm no blocker** | **new** (trivial; flagged for visibility) |

### 9.2 Design risks

| Risk | Assessment | Mitigation |
|---|---|---|
| SQLite rebuild migrations for profile tables (M4/M5) | medium — unchanged from precursor | copy-swap with `down()`; `migrate:fresh --seed` dev-only (U17); validations V1–V6 carried forward |
| Partial unique indexes (BR-33 open application, BR-54 live lease) across SQLite/PostgreSQL | low-medium | dual-engine pattern R-09: partial index where supported + identical service-layer check + tests for both |
| Denormalised snapshot columns (viewing→property/unit, match→unit, lease→owner/client) can drift from their parents | low | columns are write-once snapshots set by the creating service; documented as historical record, not live cache; composite FKs keep them workspace-safe |
| `conversations` extension touches a kit table | low | purely additive nullable columns; kit chat tests untouched and still pass; mediated features gated behind `module:` flags |
| Derived money totals (deposit received/refunded, payout gross/net) could drift from their detail rows | low | totals maintained exclusively by the domain services inside transactions; report queries recompute from detail rows; tests assert totals == sum(details) |
| Immutable `payments` on SQLite (no trigger enforcement) | accepted | app-layer append-only (no update/delete paths, ArchTest guard) + RESTRICT FKs; documented NFR-D01 |
| Anchor-index write cost on hot tables | low | one extra unique index per referenced table; reads unaffected; blueprint-sanctioned |
| 46 tables across 9 phases could drift from this design during implementation | medium | Deliverable 2 is the single source of truth; each phase's PHASE-LOG records deviations; docs status pass at R9 (C16) |

### 9.3 Assumptions

1. Single-workspace production (ADR-002) — keeps multi-workspace edge cases rare; the schema still enforces per-workspace integrity.
2. Production database is not yet populated (U17) — migrations written data-safe regardless.
3. The assignment remains the functional source of truth; blueprint entities without assignment consumers are descoped, not silently dropped (§4).
4. Currency stays MVR-first (`char(3)` columns ready for multi-currency, no conversion logic designed).

## 10. Documentation impact plan (executed only at implementation, per phase)

| Document | When | Change |
|---|---|---|
| `docs/database/physical-schema.md` | each phase | mark tables `[PHASE-n]`, replace `districts` lineage with geography, add anchor/composite-FK notation |
| `docs/database/data-dictionary.md` | each phase | new/changed table sections; status vocabulary alignment to blueprint §19 |
| `docs/database/domain-model.md` + diagrams catalogue | R3, R6, R7 | ER fragments per domain |
| `docs/phases/phase_01_geography/geography.md` deviation register | R2 | close U9 if branch `code` is approved |
| `docs/development/phase-plan.md` | R1 | re-baseline phases P2–P10 onto roadmap R1–R9 |
| Traceability matrix | R9 | map assignment FR/AR/BR rows to tables/tests |

## 11. Reconciliation verdict

- Every approved target entity (groups A–I) is mapped above with a status and a decision; none is omitted.
- The design reuses all existing infrastructure (tenancy, RBAC, modules, files, chat, notifications, audit, settings) and preserves Phase 01 geography as the location backbone.
- All structural conflicts are resolved with options/recommendations recorded; only business-input decisions remain open (§9.1), none of which changes the proposed table structures.
- The design is internally consistent: a table never references a column that does not exist, every cross-workspace reference is composite-FK enforced, and every key type matches its target (verified during the Deliverable 2 pass).

**Next:** Deliverable 2 (`FINAL-INTEGRATED-SCHEMA.md`) — the complete table-by-table schema, ER diagram, migration and seed ordering, and the tenancy/sensitive-data/history design.
