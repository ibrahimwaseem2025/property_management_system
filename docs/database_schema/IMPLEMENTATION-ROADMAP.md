# HOUSING_4_RAAJJE — Phase 02 · Deliverable 3 of 3
# Implementation Roadmap for the Remaining Schema

**File:** `phase-02-schema/IMPLEMENTATION-ROADMAP.md`
**Status:** DESIGN DELIVERABLE — plan only. Implementation starts phase by phase after owner approval of the schema set (`SCHEMA-RECONCILIATION.md`, `FINAL-INTEGRATED-SCHEMA.md`).
**Date:** 2026-12-11
**Scope:** 46 new tables + 2 profile rebuilds + 1 kit-table extension, grouped into 9 domain-oriented phases (R1–R9).

---

## 1. Working agreement (per the project's test-first phase protocol)

Every phase runs the same protocol, unchanged from Phases 1/2/01:

1. **Inspect** the actual Git state; branch `phase0N-<name>` is cut from the current tip of `phase01-geography` lineage (never from older snapshots; no rebase/force/reset ever).
2. **Tests first** — write the phase's Pest tests against the documented API; run and record the expected red failures.
3. **Commit the test-only checkpoint** (`"Phase Rn — test-first checkpoint: … (red)"`).
4. **Implement** migrations, models, factories, seeders, controllers/policies, (frontend where the phase defines a UI), i18n en/no, module registration.
5. **Run focused tests, then the full regression suite**, plus Pint, PHPStan (Larastan), `npm run typecheck`, Vitest, and `npm run build` as applicable; `migrate:fresh --seed` end-to-end.
6. **Commit implementation** separately.
7. **Produce the phase log** (`docs/phases/phase_0n_<name>/PHASE-LOG.md` + domain doc + deviation register) and recovery artifacts (`PHASE.patch`, `PHASE.bundle`) in `download/phase-0n-<name>/`.
8. **Never push** without explicit owner permission; never touch `main`.

Standing rules from the working agreement remain binding: additive migrations with `down()`; lifecycle changes only through named domain services (illegal transition → domain exception → 422); money rows append-only; decimal-only arithmetic; every new list uses explicit `visibleTo` scoping (not a global branch scope); deny-by-default authorization; no status marked "existing" in docs unless tests prove it.

## 2. Phase overview

| Phase | Domain | Tables (new) | Depends on | Key risk |
|---|---|---|---|---|
| R1 | Identity & portal profiles | 12 migrations (identity_registry, profile rebuilds, preferences + 3 pivots) | Phase 01 geography; U17 confirmation | SQLite rebuilds; encryption backfill |
| R2 | Property foundation | 8 (workspace_sequences, properties, units, registrations, history, ownerships, agreements, media) | R1 | branch derivation rules |
| R3 | Listings & availability | 2 (property_listings, listing_status_history) | R2 | three-state availability rule |
| R4 | Client acquisition & matching | 6 (inquiries + history, match_runs, property_matches, applications + history) | R3 | BR-33 partial unique dual-engine |
| R5 | Viewings & feedback | 5 (viewings + history, categories, feedback, reasons) | R3 | owner-privacy payload rules |
| R6 | Leases & contracts | 5 (leases + history, parties, documents, signatures) | R4, R5 | document immutability + activation transaction; BR-54 |
| R7 | Financial management | 9 (rent_schedules, payments, allocations, security_deposits, deposit_transactions, management_fees, owner_payouts, payout_items, payout history) | R6 | append-only ledger + arithmetic invariants |
| R8 | Maintenance & communication | 6 (maintenance_requests + history, updates, costs, conversations extension, notification_delivery_logs) | R2 (R6 for lease context) | kit-table extension must not break chat |
| R9 | Final integrity & integration validation | 0 — cross-domain verification | R7, R8 | completeness of the walkthrough dataset |

```mermaid
flowchart LR
    R1 --> R2 --> R3 --> R4 --> R6 --> R7 --> R9
    R3 --> R5 --> R6
    R2 --> R8 --> R9
    R7 --> R9
```

Frontend policy: this roadmap is schema-first. Each phase ships the backend + data layer and the *minimum* admin/portal surfaces needed to exercise it (list pages + lifecycle actions), following the kit's lean-module pattern; dashboard polish remains Phase 10 of the original phase plan. Phases R1–R3 reuse the existing Owners/Clients/Branches pages where possible.

## 3. Phase specifications

### Phase R1 — Identity and portal profiles

**Objective.** Implement AD-02/03/05/07: canonical identity registry, workspace-scoped hardened profiles, structured client preferences. Carries the approved precursor migration set (M1–M8 rebased onto geography; districts steps replaced by geography pivots).

**Migrations (in order).** `create_property_types_table` (+`PropertyTypeSeeder`) · `create_identity_registry_table` · `augment_owner_profiles` (rebuild) · `augment_client_profiles` (rebuild) · `backfill_profile_workspaces` (data) · `backfill_identity_registry` (data) · `finalize_profiles` (drop legacy id columns; validations V1–V6) · `create_client_preferences_table` · `create_client_preferred_islands_table` · `create_client_preferred_local_areas_table` · `create_client_preferred_property_types_table` · `backfill_client_preferences` (default row per client + `preferred_islands` parse onto seeded islands).

**Models & relationships.** `Profiles\IdentityRegistry` (+ `IdentityVault` service: encrypt/decrypt/normalise/HMAC; masked accessors) · `Profiles\OwnerProfile` rebuilt (`workspace`, `branch`, `identityRegistry`, `verifier` relations; `SoftDeletes`; encrypted casts; updated `SENSITIVE`/`logOnly` sets) · `Profiles\ClientProfile` rebuilt (+ `manager`, `nationalityCountry`) · `Profiles\ClientPreference` (+ `preferredIslands`, `preferredLocalAreas`, `preferredPropertyTypes` belongsToMany) · `Geography\Country` relation use · morph aliases `owner_profile`/`client_profile` (already registered).

**Factories.** `IdentityRegistryFactory`, updated `OwnerProfileFactory`/`ClientProfileFactory` (workspace/branch/status-aware, composite-FK-safe), `ClientPreferenceFactory`.

**Seeders.** `PropertyTypeSeeder` (global) · `ProfileDemoSeeder` (staff + owners + clients + identities + preferences; synthetic identity numbers through the production `IdentityVault`).

**Authorization.** Existing permissions reused (`view/manage owner profiles`, `view/manage client profiles`, `view owner/client sensitive data`); new: none required for R1. Policies gain `identityRegistry` reveal gating; `BranchAccess::branchIdsFor` integration is **deferred to R2** (UD-01 gate). Cross-workspace lookup semantics change (breaking-change register §14.3 of the precursor — re-express the Phase 2 tests).

**Tests (write first — expect red).** `IdentityRegistryTest`: encryption at rest (ciphertext ≠ plaintext in DB), blind-index uniqueness per (workspace, type), same-document owner+client sharing one row, cross-workspace duplicate allowed, hash never in JSON/logs, masked accessor. `OwnerProfileTest`/`ClientProfileTest` updated: workspace scoping, RESTRICT user FK, soft delete, status lifecycle, composite-FK violations (raw-insert tests), cross-workspace 404s. `ClientPreferenceTest`: default-row uniqueness (partial unique, dual engine), pivot cascades, BR-15 static test (criteria never read sex/DOB). Backfill tests: V1–V6 validations, idempotency, quarantine reporting. Isolation suite per the kit pattern.

**Docs.** `docs/phases/phase_02_profiles/PHASE-LOG.md` + `profiles.md` (decisions, V-validation evidence) · data-dictionary §3 update · precursor §15 deviation register carry-over.

**Gates.** Focused tests green → full suite green (741 baseline + new) → Pint/PHPStan/vue-tsc/Vitest/build → `migrate:fresh --seed`. **Execution precondition: U17** (owner confirms the dev-database assumption). Rollback plan: rebuild `down()` swaps + M7 reverse (§13 of Deliverable 2).

### Phase R2 — Property foundation

**Objective.** Registrations, approved properties, units, ownership history, management agreements, media; sequence infrastructure; branch derivation. Registers the `properties` module.

**Migrations.** `create_workspace_sequences_table` · `create_properties_table` · `create_property_units_table` · `create_property_registrations_table` · `create_property_registration_history_table` · `create_property_ownerships_table` · `create_property_management_agreements_table` · `create_property_media_table`.

**Models & services.** `Property\{Property, PropertyUnit, PropertyRegistration, PropertyOwnership, PropertyManagementAgreement, PropertyMedia}` · `Property\PropertyLifecycle` (submit/review/approve/reject/withdraw transitions; approval transaction: property + unit + ownership + `approved_property_id` + history) · `Property\ReferenceAllocator` (workspace_sequences; unique-violation retry) · `Property\BranchResolver` (island → branch via `branch_service_areas`; deterministic when one branch covers the island; staff-adjustable) · all `BelongsToWorkspace` + `LogsActivity` + `BroadcastsResourceChanges` from controllers.

**Factories/Seeders.** Factories for the six models (anchor/composite-FK-safe) · `PropertyDemoSeeder` (registrations in draft/submitted/approved states; a single-unit Malé apartment; a 3-unit Hulhumalé building; one 60/40 co-ownership; one percentage agreement).

**Authorization.** Module `properties` registered (files capability on; `property` + `property_registration` morph aliases; `config/properties.php`). New permissions: `view properties`, `manage properties`, `verify properties` (Admin, Branch Manager; Specialist per provisioning decision). Policies + `assertBelongs` 404 pattern. **[GATED UD-01]**: if branch-level authorization is approved, `BranchAccess` + `PropertyPolicy::visibleTo` land here; otherwise workspace-scoped only (recorded deviation).

**Tests.** `PropertyRegistrationLifecycleTest` (legal/illegal ST-01 transitions, BR-14 phone-verified gate, approval creates property+unit+ownership atomically, duplicate conversion blocked, rejection requires reason) · `PropertyTest`/`PropertyUnitTest` (unique codes, unit condition vs occupancy, composite-FK raw-insert violations, soft delete) · `PropertyOwnershipTest` (dated history, percentage bounds, current-ownership derivation) · `ManagementAgreementTest` (fee terms capture, overlap rule) · `BranchDerivationTest` (BR-20 via coverage; archived branch blocked BR-07) · `ReferenceAllocatorTest` (race: parallel allocation keeps uniqueness) · seeder tests · branch A/B isolation.

**Docs.** `docs/phases/phase_03_properties/PHASE-LOG.md` + `properties.md` · data-dictionary §4 rewritten to the units model · physical-schema status pass.

### Phase R3 — Listings and availability

**Migrations.** `create_property_listings_table` · `create_listing_status_history_table`.

**Models & services.** `Listings\PropertyListing` + `ListingStatusHistory` · `Listings\ListingLifecycle` (publish gate: property approved + ownership valid + unit `active` + owner active; suspend/withdraw/expire; `rented`/`available` written only by the lease service in R6 — enforced by not exposing any staff path) · search scope `scopeSearchable` (published + available).

**Seeders.** `ListingDemoSeeder` (one published/available, one reserved).

**Authorization.** Module `listings` (morph alias `property_listing`); permissions `view listings`, `manage listings`, `publish listings`; owner-facing read of own listings via profile ownership.

**Tests.** `ListingLifecycleTest` (publication gates, expiry, suspended not searchable) · `ListingAvailabilityTest` (three-state rule; `rented` immune to staff writes) · `ListingStatusHistoryTest` · search visibility (branch A/B, cross-workspace) · seeder test.

**Docs.** data-dictionary §6 analog; domain-model ER fragment.

### Phase R4 — Client acquisition and matching

**Migrations.** `create_client_inquiries_table` · `create_inquiry_status_history_table` · `create_match_runs_table` · `create_property_matches_table` · `create_rental_applications_table` · `create_application_status_history_table`.

**Models & services.** `Acquisition\{ClientInquiry, MatchRun, PropertyMatch, RentalApplication}` + histories · `Acquisition\InquiryLifecycle` · `Acquisition\MatchmakerService` (+ queued job; criteria = preferences only; writes runs + matches; never mutates listings/units) · `Acquisition\ApplicationLifecycle` (submit gates: client `active`, listing published/available; review transitions; BR-33 open-application cap from `app_settings`).

**Seeders.** `AcquisitionDemoSeeder` (portal inquiry → converted; walk-in inquiry; one match run with 2 matches; one application under review).

**Authorization.** Module `acquisition` (morph aliases `client_inquiry`, `rental_application`); permissions `view inquiries`, `manage inquiries`, `manage matches`, `manage applications`; Receptionist gets inquiry/viewing (R5) manage; Specialist gets matches/applications.

**Tests.** `InquiryTest` (identification invariant, routing, history) · `MatchRunTest` (traceability header, counts, failure state) · `MatchmakerTest` (**BR-15 static + fixture test: sex/DOB never read**; score/reason shape; `unique(listing, client)`; rerun refreshes) · `ApplicationLifecycleTest` (ST-03 transitions, BR-33 partial unique **on both engines** + friendly 422, offered rent bounds, `converted_to_lease` written only by R6) · isolation suite.

**Docs.** data-dictionary §5 rewrite; workflows note for receptionist queues.

### Phase R5 — Viewings and feedback

**Migrations.** `create_viewings_table` · `create_viewing_status_history_table` · `create_viewing_feedback_categories_table` (+`ViewingFeedbackCategorySeeder`) · `create_viewing_feedback_table` · `create_viewing_feedback_reasons_table`.

**Models & services.** `Viewings\{Viewing, ViewingFeedback}` + history · `Viewings\ViewingLifecycle` (schedule/confirm/reschedule with collision check for escort, complete requires `staff_user_id` + `completed_at`, cancel/no_show with reason) · `Viewings\OwnerInsightsQuery` (counts, reason percentages via categories, anonymised timeline — payload-key tested).

**Seeders.** `ViewingDemoSeeder` (completed viewing with feedback: interested + PRICE_HIGH + owner_summary; one scheduled).

**Authorization.** Permissions extend module `acquisition`: `manage viewings`, `record viewing feedback`; Receptionist schedule-only (completion/feedback denied — BAC matrix); Owner reads only `owner_summary`-based aggregates.

**Tests.** `ViewingLifecycleTest` (BR-41 future scheduling, escort rule BR-42, reschedule collisions, status history) · `ViewingFeedbackTest` (**payload-key tests: owner response contains `owner_summary`/counts and never `comments`/client names**; BR-44/46; minimum-n threshold setting) · category seeder test · `OwnerInsightsQueryTest` (percentages vs fixture) · isolation.

**Docs.** data-dictionary §5 (docs corpus) alignment; owner-dashboard data source note.

### Phase R6 — Leases and contractual records

**Migrations.** `create_leases_table` · `create_lease_status_history_table` · `create_lease_parties_table` · `create_lease_documents_table` · `create_lease_signatures_table`.

**Models & services.** `Leases\{Lease, LeaseParty, LeaseDocument, LeaseSignature}` + history · `Leases\LeaseLifecycle` (draft → pending approval (BR-52 `approved_by/at`) → `awaiting_signatures`; activation transaction: status `active` + `activated_at` + listing `rented` + `security_deposits` row + advance/first rent schedules; termination/cancellation flows; renewal successor via `renewed_from_lease_id` + reminder dedupe) · `Leases\ContractGenerator` (PDF via kit file system → `lease_documents` v_n + SHA-256 hash + terms snapshot) · `Leases\SignatureService` (typed/drawn; hash match; version bump voids pending signatures; both-signed check).

**Seeders.** `LeaseDemoSeeder` (application → approved lease, document v1, dual signatures, active).

**Authorization.** Module `leases` (morph alias `lease`; `lease` gains files capability for contracts via `file_items`); permissions `view leases`, `manage leases`, `approve leases`; owner/client sign via self-service policy (own lease, own signature row only).

**Tests.** `LeaseLifecycleTest` (ST-05 transitions, BR-52 approval gate, end-date computation table test incl. leap year, timezone storage) · `LeasePartialUniqueTest` (BR-54 one live lease per unit — partial index on pg **and** SQLite + friendly 422) · `LeaseDocumentTest` (version immutability after signature, hash integrity, terms snapshot) · `LeaseSignatureTest` (dual signature on same final version → `fully_signed_at`; version bump voids; hash mismatch rejected; concurrent-signature race → single activation) · `LeasePartyTest` (exactly-one-of, guarantor) · renewal successor test · activation transaction atomicity test.

**Docs.** data-dictionary §6 rewrite (lease_documents absorbs lease_versions); signature-evidence caveat from the blueprint carried into the phase doc.

### Phase R7 — Financial management

**Migrations.** `create_rent_schedules_table` · `create_payments_table` · `create_payment_allocations_table` · `create_security_deposits_table` · `create_deposit_transactions_table` · `create_management_fees_table` · `create_owner_payouts_table` · `create_owner_payout_items_table` · `create_owner_payout_status_history_table`.

**Models & services.** `Finance\{RentSchedule, Payment, PaymentAllocation, SecurityDeposit, DepositTransaction, ManagementFee, OwnerPayout, OwnerPayoutItem}` + history · `Finance\ScheduleGenerator` (on activation + scheduler; period/due-date table incl. short months; no regeneration of settled periods) · `Finance\PaymentRecorder` (**append-only**: no update/delete paths + ArchTest guard; receipt numbering from sequences; external-reference de-dup; reversal/refund rows) · `Finance\AllocationService` (transactional; caps both sides; soft reversal) · `Finance\DepositService` (movements; deduction reason + actor; totals sync) · `Finance\FeeCalculator` (reads active agreement; percentage/fixed; snapshots rate) · `Finance\PayoutCalculator` (monthly per lease; items from receipts + fees; totals asserted; approval → paid; statement PDF via file_items).

**Seeders.** `FinanceDemoSeeder` (advance + deposit receipt + 2 monthly payments with allocations incl. one partial; one fee row; month-1 payout calculated + approved).

**Authorization.** Module `finance`; permissions `view finance`, `record payments`, `manage allocations`, `manage deposits`, `manage fees`, `approve payouts`; client sees own schedules/payments (derived balances); owner sees own payouts/statements (anonymised ledger payload for tenant names — per owner-dashboard spec).

**Tests.** `ScheduleGenerationTest` (frequency table, leap/short months, void+recreate) · `PaymentLedgerTest` (immutability: model unguarded-columns check + ArchTest; reversal semantics; receipt-number race; external-reference de-dup) · `AllocationTest` (Σ ≤ payment, Σ ≤ schedule, partial payment, soft reversal traceability, concurrency transaction test) · `DepositTest` (balance derivation, deduction rules §17.5.6, totals == Σ movements) · `ManagementFeeTest` (agreement-driven rate — **no universal %**; fixed vs percentage; void/recompute) · `PayoutTest` (arithmetic table test, `UNIQUE(lease_id, period_month)`, items reconcile to header, approval flow, void) · finance branch isolation (payments/payouts per branch) · owner anonymised payload test.

**Docs.** data-dictionary §7 rewrite; NFR-D01 note; ADR-009 confirmation.

### Phase R8 — Maintenance and communication integration

**Migrations.** `create_maintenance_requests_table` · `create_maintenance_status_history_table` · `create_maintenance_updates_table` · `create_maintenance_costs_table` · `add_business_context_to_conversations_table` (additive; kit-safe) · `create_notification_delivery_logs_table`.

**Models & services.** `Maintenance\{MaintenanceRequest, MaintenanceUpdate, MaintenanceCost}` + history · `Maintenance\MaintenanceLifecycle` (triage/assign/progress/resolve/close; visibility-flagged updates) · `Chat\MediatedConversationService` (context threads on `conversations.kind='mediated'`; participant rules; no owner↔client direct threads) · `Notifications\DeliveryLogger` (wraps mail/sms sending; writes `notification_delivery_logs`; no bodies) · scheduler jobs wired to existing reminder settings (renewal reminders with `renewal_reminder_sent_at` dedupe; payment/maintenance events).

**Seeders.** `MaintenanceDemoSeeder` (client-reported resolved request with visible/internal updates + approved cost).

**Authorization.** Module `maintenance` (morph alias `maintenance_request`; files capability); permissions `view maintenance`, `manage maintenance`, `record maintenance costs`; portal visibility via `is_owner_visible`/`is_client_visible`; delivery logs are staff/admin read.

**Tests.** `MaintenanceLifecycleTest` (ST-07 transitions, reporter/lease context, resolution notes) · `MaintenanceVisibilityTest` (BR-82: internal updates never in owner/client payloads; owner vs client flag matrix) · `MaintenanceCostTest` (approval immutability) · `MediatedConversationTest` (existing kit chat regression **must stay green**; mediated thread access rules; AC-9.3 no direct owner↔client thread; context binding) · `DeliveryLogTest` (attempts recorded, failure reason, no sensitive content) · reminder dedupe test.

**Docs.** data-dictionary §1.2/§8 alignment; chat-extension note in `docs/realtime-and-broadcasting.md` if broadcasting is wired.

### Phase R9 — Final integrity and integration validation

**Objective.** Prove the whole schema works as one system; freeze the design into the docs.

- **Integrated walkthrough test** (Pest, seeds the full demo dataset): owner onboarding → registration → approval → listing → inquiry → viewing → feedback → application → lease → signatures → activation → schedules → payments → allocations → deposit → fee → payout → maintenance — asserting cross-domain invariants end to end (listing `rented`, schedule settlement derived, payout reconciliation, audit entries).
- **Integrity sweep:** FK action matrix verified by raw-insert tests (RESTRICT paths); anchor/composite-FK coverage check (every cross-workspace reference); partial-unique dual-engine re-run; orphan checks; `EXPLAIN`-based index sanity on the seeded volume (PostgreSQL where available).
- **Full gates:** complete Pest suite, Pint, PHPStan, vue-tsc, Vitest, production build, `migrate:fresh --seed` on a clean database.
- **Docs status pass (C16):** physical-schema/data-dictionary/domain-model fully re-baselined; deviation registers closed or carried; traceability matrix mapping assignment FR/AR/BR rows → tables/services/tests; phase-plan re-baselined to R1–R9 reality.
- **Recovery artifacts:** full `PHASE.patch`/`PHASE.bundle` set for every phase verified restorable in sequence.

## 4. Authorization/permission build order (summary)

| Phase | New permissions (seeded via `RoleAndPermissionSeeder`) |
|---|---|
| R1 | none (reuses profile permissions) |
| R2 | `view properties`, `manage properties`, `verify properties` |
| R3 | `view listings`, `manage listings`, `publish listings` |
| R4 | `view inquiries`, `manage inquiries`, `manage matches`, `manage applications` |
| R5 | `manage viewings`, `record viewing feedback` |
| R6 | `view leases`, `manage leases`, `approve leases` |
| R7 | `view finance`, `record payments`, `manage allocations`, `manage deposits`, `manage fees`, `approve payouts` |
| R8 | `view maintenance`, `manage maintenance`, `record maintenance costs` |

Role mapping follows the implemented matrix (Admin: all; Branch Manager: all branch-scoped; Staff/Specialist: operational manage minus sensitive/finance approvals; Receptionist: inquiries + viewings + payment recording per role spec; Owner/Client: self-service only). MFA scope unchanged (U3).

## 5. Integrated development dataset (DatabaseSeeder design)

One coherent story, built cumulatively by the per-phase demo seeders (§6 of Deliverable 2), guarded and idempotent:

1. **Organisation:** workspace *Housing_4_Raajje*; branches MLE/HUL/VIL; coverage rows; sequences initialised.
2. **People:** super-admin + admin; Malé branch manager; specialist (Malé + Hulhumalé); receptionist (Malé); 2 owners (A: full verified with bank details; B: pending, later suspended); 3 clients (preferences: Henveiru 1–2 BR ≤ 25k; Hulhumalé furnished 2–3 BR; Villingili budget studio); owner A also holds a client profile sharing one identity row (the dual-role case, exercised deliberately).
3. **Property:** registration 1 (Malé, Henveiru, 2 BR) → approved → property + unit + 100 % ownership; registration 2 (Hulhumalé 3-unit building) → approved + 10 % percentage agreement; registration 3 left `under_review`; one 60/40 co-ownership on the building.
4. **Discovery:** one published/available listing (unit Malé-2BR), one reserved (HUL unit 1); portal inquiry (converted) + walk-in (new); match run for client 1 with 2 matches (reason JSON populated).
5. **Viewings:** completed viewing (feedback: interested, PRICE_HIGH, owner_summary) + scheduled viewing.
6. **Lease:** client 1 application approved → active lease on the Malé unit (12 months, 25,000 MVR, advance 1 month, deposit 1 month), document v1 dual-signed.
7. **Finance:** deposit received (held); advance + month-1 rent receipts with allocations (month-2 schedule open/partially paid); 10 % fee rows; month-1 payout calculated → approved.
8. **Maintenance:** client-reported plumbing request resolved with internal + visible updates and one approved cost.

Rules: synthetic identity numbers through `IdentityVault`; no real personal data; every seeder `firstOrCreate`-idempotent and prerequisite-guarded; `DatabaseSeeder` order exactly as Deliverable 2 §6; re-runnable via `make rebuild`.

## 6. Definition of done (every phase)

1. Test-first red checkpoint committed before implementation; red run observed and recorded.
2. Focused tests + full suite green (only the documented environmental set may fail); zero regressions against the previous phase baseline.
3. Pint (`--test` all files), PHPStan 0 errors, vue-tsc clean, Vitest green, production build OK (as applicable to the phase's surface).
4. `migrate:fresh --seed` succeeds; seeded dataset matches the phase's demo-seeder contract.
5. Isolation tests pass (branch A/B, cross-workspace 404/403, external-vs-staff, sensitive-field absence).
6. Implementation commit + separate phase-log commit; recovery artifacts produced; working tree clean; nothing pushed.
7. Docs updated for the phase's tables (data dictionary entries, physical-schema status flags, deviation register entries).
8. Any blueprint deviation or deferred decision recorded in the phase log — never silent.

## 7. Execution boundaries

- **Not authorised by this design package:** modifying Phase 01 geography, kit auth/workspace/RBAC architecture, or any existing migration; implementing beyond the approved schema (no amenities, no marketplace, no invoicing); seeding anything resembling real personal data; pushing to remotes.
- **Owner gates before specific phases:** U17 before R1's rebuild migrations; UD-01 before R2's branch-authorization code; U4′/U7′ confirmation before R1's preference backfill mapping is finalised; U9 before any branch `code` migration; U5 inputs (fee defaults) before R7's fee seeder.
- Every phase logs its own deviations; the design documents here remain the single source of truth and are updated only through the documented docs-status passes.

---

*End of roadmap. Recommended first action upon approval: Phase R1 kick-off (inspect Git state → test-first checkpoint), with U17/U4′/UD-01 confirmations requested from the owner in the same message.*
