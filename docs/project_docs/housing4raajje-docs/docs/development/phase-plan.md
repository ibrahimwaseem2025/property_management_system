# Development Phase Plan and Implementation Specifications

Audience: you, and Z.ai (or any coding agent) implementing later. Specifications state *what and why*, not code. Tests and acceptance criteria are mandatory per phase.

## 1. Working agreement for Z.ai (put at the top of every prompt)

1. Read, in order: `docs/README.md`, the phase's section below, and the documents it cites. If something conflicts, **stop and report**; do not invent.
2. **Extend the kit.** Follow the `Branch` module as the template: `app/Domains/<Domain>`, workspace scoping, module-registry row, morph alias, activity log, `BroadcastsResourceChanges` (called from controllers/services), tests per Phase 1 style. Do not replace Fortify, Spatie, Inertia, file system, chat or notifications.
3. Do not edit Phase 1 migrations. Additive migrations only, each with `down()`.
4. Every new route passes policy + permission; every new list uses `visibleTo`. Deny by default.
5. Lifecycle changes only through the named service; invalid transitions throw a domain exception → HTTP 422.
6. Money rows are append-only. No float math: decimals only.
7. Do not mark a status `[EXISTING]` in docs unless tests prove it.
8. Keep Pint, Larastan, Pest, Vitest and vue-tsc green; report any pre-existing failures separately (17 environmental failures exist).
9. Stay inside the phase scope. Log extra ideas in `docs/development/backlog.md`; do not build them.
10. **AI-use boundary** (assignment §5): see §5 below. Agent output must be reviewed, understood and, for core logic, authored by the student.

## 2. Dependency map

```mermaid
flowchart TD
    P1["P1 Branches - DONE locally"] --> P2["P2 Foundation: accounts, roles, branch authz, MFA, districts"]
    P2 --> P3["P3 Owners and clients"]
    P3 --> P4["P4 Properties and verification"]
    P4 --> P5["P5 Search, matching, applications"]
    P4 --> P6["P6 Viewings, feedback, owner insights"]
    P5 --> P6
    P5 --> P7["P7 Leases and signatures"]
    P6 --> P7
    P7 --> P8["P8 Payments, deposits, payouts"]
    P7 --> P9["P9 Maintenance, notifications, mediated chat, inquiries"]
    P8 --> P10["P10 Reports, dashboards, hardening, submission"]
    P9 --> P10
```

Cross-cutting from P2 on: notification service skeleton (email) so each phase emits its events; isolation tests; activity log.

## 3. Phase specifications

Common to all phases: tests listed are *in addition to* the Phase 1 test style; each phase ends with the isolation tests for its tables (SR-06/07) and a `migrate:fresh --seed` check.

### Phase 2 — Foundation (accounts, roles, branch authorization)
- **Required existing:** Branches `[PHASE-1]`, Fortify, Spatie teams, workspace middleware.
- **New entities:** OwnerProfile/ClientProfile, `branches.code` only if approved, `districts`; seeded roles/permissions; app-settings keys. No global `users.account_type` migration.
- **Backend:** `BranchAccess`; `BranchPolicy`; role/permission seeder per SEC-01; staff provisioning service (UC-01); profile/role route middleware; separate owner/client registration endpoints; filter staff pickers/member lists/chat pickers by workspace membership and staff roles; branch delete blocked by districts; notification skeleton; disable Equipment module.
- **Frontend:** staff create wizard, branches "my branches" filter, district admin page, MFA enrolment prompt.
- **Authorization:** SEC-01 rows for branches, staff, master data.
- **Edge cases:** user with both manager and staff role in multiple branches; manager removed; super-admin bypass; existing users backfilled `staff`.
- **Tests:** matrix dataset test; branch A vs B isolation; external user cannot appear in branch staff picker or member list; MFA redirect; role seeder idempotent; workspace resolution tests.
- **Acceptance:** AC-2.1 Admin provisions staff with multiple branches. AC-2.2 Specialist of Branch 1 cannot see or edit Branch 2 data in the Branch module. AC-2.3 Manager edits only own branch. AC-2.4 Staff cannot reach app without MFA. AC-2.5 All tests green. 
- **Blocked by UD:** UD-01, UD-02 (needs approval).
- **Diagrams/specs:** SYS-06, SEC-01..04, WF-11, ADR-003/004/005.
- **Student-authored recommended:** `BranchAccess` and policy logic, matrix definition. **AI-assist acceptable:** boilerplate, seeders, test scaffolding (reviewed).

### Phase 3 — Owners and clients
- **Depends:** P2.
- **Entities:** `owner_profiles`, `client_profiles`, `client_preferred_districts`.
- **Backend:** registration actions (UC-03/04), encrypted casts + hash, phone verification (provider TBD; manual staff verification fallback), staff verification queue, profile policies with field-level masking, directory scopes (BR-18), receptionist contact-only edit.
- **Frontend:** `/register/owner`, `/register/client`, portal shell + profile page, staff directories, queue.
- **Edge cases:** duplicate ID; under-18; same user registering twice; staff-assisted registration; sensitive field masking in exports/logs (activity log must not store plaintext IDs).
- **Tests:** SR-07/08; registration creates the correct profile; owner cannot access staff routes; receptionist cannot read ID/bank; activity log excludes sensitive values.
- **Acceptance:** AC-3.1 Owner and client self-register on distinct forms. AC-3.2 Identity numbers encrypted in DB and masked in UI. AC-3.3 Staff of Branch X cannot open a client unrelated to X.
- **UD:** UD-04, UD-14.

### Phase 4 — Properties and verification
- **Depends:** P3, districts.
- **Entities:** `properties`, `property_reviews`; `Property` as `FileOwner`.
- **Backend:** `PropertyLifecycle`, reference generator, branch derivation, owner phone tag, verification queue per branch, availability toggle, edit-after-approval rule (UD-15), image/document upload through file system, activity log.
- **Frontend:** S-10..S-13.
- **Edge cases:** district inactive; branch archived (BR-07); owner suspended while property approved; reviewer = author; concurrent review.
- **Tests:** ST-01/ST-02 transitions (legal/illegal); branch derived correctly; cross-branch review denied; owner cannot approve own; listing visibility rule BR-23; file policy.
- **Acceptance:** AC-4.1 Submitted property appears only in the correct branch queue. AC-4.2 Rejection requires notes. AC-4.3 Under-maintenance property disappears from search (tested via query object). AC-4.4 Each property records creator and verifier.
- **UD:** UD-05, UD-12, UD-15, UD-18.

### Phase 5 — Search, matching, applications
- **Depends:** P4.
- **Entities:** `rental_applications`, `property_matches`.
- **Backend:** `PropertySearch` (indexed filters, pagination), `MatchmakerService` + queued job, `ApplicationLifecycle`, cap setting, partial unique index + service check.
- **Frontend:** S-14..S-18.
- **Edge cases:** rent changed after application; property becomes unavailable; client changes criteria; sex/DOB never read by matcher (assert in test by static check or by fixture).
- **Tests:** BR-15 test; duplicate application blocked at both layers; not_selected path (completed in P7); search excludes non-approved/non-available; address masking before viewing (UD-16).
- **Acceptance:** AC-5.1 Client finds only listable properties by rooms/rent/district. AC-5.2 Approving a property produces matches for eligible clients only. AC-5.3 Branch staff see only their branch's applications.
- **UD:** UD-07, UD-16.

### Phase 6 — Viewings, feedback, owner insights
- **Depends:** P4, P5 (application link optional).
- **Entities:** `feedback_reasons` (seed), `viewings`, `viewing_feedback`, `viewing_feedback_reasons`.
- **Backend:** `ViewingLifecycle`, overlap check for escorts, `OwnerInsightsQuery` (counts, percentages, anonymised timeline), threshold setting.
- **Frontend:** S-19, S-20 (chart component).
- **Edge cases:** completion without feedback; reschedule collisions; owner payload leaking client identity; percentages with small n.
- **Tests:** payload-key tests for owner endpoints; BR-43/44/46; escort must be branch staff; no-show not counted.
- **Acceptance:** AC-6.1 Owner sees total views, reason percentages and an anonymised timeline. AC-6.2 Raw client comments are never visible to owners. AC-6.3 Receptionist can schedule but cannot complete or see comments.
- **UD:** UD-17.

### Phase 7 — Leases and signatures
- **Depends:** P5, P6.
- **Entities:** `leases`, `lease_versions`, `lease_signatures`; `LeaseVersion` contract documents use `file_items`.
- **Backend:** `LeaseLifecycle`, `LeaseTimeline`, contract generator (PDF + SHA-256), `SignatureService`, partial unique live lease, activation transaction (BR-57), renewal scan command, termination flow.
- **Frontend:** S-21..S-23.
- **Edge cases:** terms edited after freeze; one party signs old version; both sign simultaneously (race); application withdrawn mid-flow; owner changed on property; leap-year end date; clock/timezone (store UTC, display Indian/Maldives time).
- **Tests:** ST-05 transitions; version bump voids signatures; hash mismatch rejected; concurrent signature → single activation; BR-54; end-date calculation table test.
- **Acceptance:** AC-7.1 Lease records executing staff id, creation date, term, rent, deposit, advance, method. AC-7.2 Lease activates only after both signatures on the current version. AC-7.3 Property shows `rented` and an anonymised ledger shortcut. AC-7.4 Second live lease on a property is impossible.
- **UD:** UD-06, UD-09, UD-10.
- **Student-authored recommended:** lease lifecycle and signature rules (core assignment logic).

### Phase 8 — Payments, deposits, payouts
- **Depends:** P7.
- **Entities:** `lease_charges`, `payments`, `owner_payouts`.
- **Backend:** `ChargeGenerator` (on activation + scheduler for later months), `PaymentRecorder` (lock, cap, receipt numbering), reversal, refund approval, `PayoutCalculator` (monthly, cash basis), statement PDF, overdue computation.
- **Frontend:** S-24..S-27.
- **Edge cases:** partial payments; overpayment attempt; reversal after payout calculated; leap/short months; early termination mid-month; fee-rate change after lease creation (snapshot).
- **Tests:** NFR-D01 no update/delete path; balance property tests; payout arithmetic table test; staff finance isolation by branch; owner anonymised ledger payload.
- **Acceptance:** AC-8.1 Client sees own charges and payments. AC-8.2 Owner earnings = receipts − fee, statement downloadable. AC-8.3 Deposit is excluded from earnings and refundable only with approval.
- **UD:** UD-03, UD-13.

### Phase 9 — Maintenance, notifications, mediated chat, inquiries
- **Depends:** P7 (active lease context); notifications skeleton from P2.
- **Entities:** `maintenance_requests`, `maintenance_updates`, `inquiries`; `conversations` extension.
- **Backend:** `MaintenanceLifecycle`; FR-2 events (renewal due via scheduler with dedupe, payment recorded, maintenance submitted); SMS channel if chosen; mediated conversation factory; chat restrictions for external users.
- **Frontend:** S-28..S-31.
- **Edge cases:** reporter's lease ends; internal vs public updates leakage; reminder duplicates; provider outage.
- **Tests:** SR-17; reminder dedupe; BR-80/82; notification fakes for each event; queue retry.
- **Acceptance:** AC-9.1 Client with active lease can submit and track a request; branch staff and owner are notified. AC-9.2 Renewal reminders go out once per threshold. AC-9.3 Owner and client cannot start a private direct chat.
- **UD:** UD-11, SMS provider.

### Phase 10 — Reports, dashboards, hardening, submission
- **Depends:** P8, P9.
- **Backend:** report query classes (occupancy, finance, staff performance, escalations), dashboard widgets per role, export, performance review (indexes), backup/restore drill, remove demo modules, seed realistic demo data.
- **Frontend:** S-32, S-33; polish to match prototype.
- **Tests:** report branch scoping; performance smoke on seeded volume; full role walk-through (E2E or manual script).
- **Acceptance:** AC-10.1 Manager sees only own branches' reports. AC-10.2 All assignment features demonstrable end-to-end in the screenshot plan. AC-10.3 Demo modules removed; docs updated.

## 4. Test strategy (all phases)

| Level | Tool | What |
|---|---|---|
| Unit | Pest | Services, lifecycles, calculators (dates, money) |
| Feature | Pest | Routes × roles × scope (matrix-driven) |
| Isolation | Pest | Every module: branch A vs B, owner A vs B, client A vs B, external vs staff |
| Frontend | Vitest + vue-tsc | Forms, status badges, role navigation |
| Static | Pint, Larastan | Style, types |
| Manual | Script | Screenshot plan, full role walk-through |

## 5. AI-use boundary (assignment §5, summary)

The assignment allows AI as *supportive assistance* and prohibits generating full modules/application. I cannot tell you where your instructor draws the line. Ask in writing. A conservative way to work:
- **Student writes:** domain rules and lifecycles (lease, signatures, payments, matchmaker), authorization policies, the data-dictionary decisions, and the report text in your own words.
- **AI may assist (reviewed line by line):** boilerplate, factories/seeders, test scaffolding, refactoring suggestions, explaining errors.
- **Always:** keep a short log of what AI helped with; be ready to explain any file in a viva.
See `compliance-and-templates.md` §2.
