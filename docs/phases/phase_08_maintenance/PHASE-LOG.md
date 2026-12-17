# PHASE-LOG — Phase R8: Maintenance and communication (HOUSING_4_RAAJJE)

Branch: `phase08-r8-r9-maintenance-validation` · Base: the R7 tip (`982c271` — `origin/dev` `c16b7ac` + Phase-01 + R1..R7, 26 commits ahead of `origin/dev`) · Test-first: the red checkpoint `f6d4d86` · Implementation: `b73d7fa` · Docs: this commit

## 1. Objective

Implement Phase R8 per the approved assignment block: the ST-07 maintenance pipeline (`maintenance_requests` + `maintenance_status_history` + `maintenance_updates` + `maintenance_costs`), the kit-safe conversations business context (`kind`/`context_type`/`context_id`/`branch_id` — §1.2), the outbound-communication telemetry (`notification_delivery_logs` behind `Notifications\DeliveryLogger`), the BR-85 notification events (maintenance submitted, payment recorded, renewal reminder with the R6 stamp dedupe), the BR-84 mediated-conversation layer (`MediatedConversationService` + the kit store guard — AC-9.3), the `maintenance` module (morph alias `maintenance_request`, files capability ON) with the three-permission matrix, and the `MaintenanceDemoSeeder` slice of the integrated dataset (client-reported resolved request with visible/internal updates + one approved cost). Schema and backend only — no staff/portal UI (the R6-D7/R7 precedent; the policies and payload shapers are the future surfaces' entire backend contract).

## 2. Repository baseline (verified this session)

- Branch cut from the R7 tip `982c271`; 26 commits ahead of `origin/dev` (`c16b7ac` unchanged — never pushed, per the standing no-push rule).
- The sandbox recycle had wiped the R7 session's 512M PHP ini (the default 128M dies inside the admin backup tests' mime detection and the blade-icons manifest during the full-suite run) — the ini was rebuilt at `/home/z/my-project/tools/php/php.ini` (documented environment tooling, not repo content).
- The full R1–R7 suite re-proved green before the branch was cut (1209 tests at the R7 baseline).

## 3. Execution decisions (roadmap-sanctioned; the register below carries the details)

- **The assignment's R8 permission list is authoritative** — `view maintenance` / `manage maintenance` / `record maintenance costs`; the planning matrix's `submit maintenance` and `use mediated chat` are folded (R8-D1).
- **The composite child-FK doctrine (R3-D7) applies to all four new tables**; the `lease_id` context rides composite nullOnDelete exactly like the R6 `leases.application_id` precedent.
- **BR-82 is enforced IN the query**, not in the payload composer (`scopeVisibleTo`) — a future service cannot accidentally leak an internal note; the portal flags narrow on top and can never relax the visibility.
- **The kit chat is touched at exactly two points**: the store's composition gate (BR-84, a 422 on external-only sets) and the `kind` stamp on create. The ENTIRE pre-R8 chat suite rides in the regression set — staff↔staff conversations are byte-identical behavior (internal, 1:1 dedupe unchanged).
- **The BR-85 send path is delivery-logged at the channel level**: a `DeliveryLoggedMailChannel` replaces the plain `mail` channel for the three housing notifications, delegating to `DeliveryLogger` (try/catch → the append-only telemetry row, either outcome). `PaymentRecorder` dispatches the payment event AFTER its transaction commits — a notification failure must never roll the ledger back.
- **The renewal reminder is scheduler-driven over the R6 seam**: `leases:send-renewal-reminders` sweeps active leases inside the settings windows, calls `LeaseLifecycle::flagRenewalReminder` (the R6 stamp IS the dedupe), and notifies on a successful flag only. The R8 phase ships the runner the R6 phase-log promised; the `expiring` transition runner stays deferred (R6's own register).

## 4. Test-first evidence

- Checkpoint commit `f6d4d86` — the R8 suites (red, 54 tests, 0 assertions) against the R7 code: missing `App\Domains\Maintenance\*`, `MediatedConversationService`, `DeliveryLogger`, the reminder command and the six tables — exactly the documented expectation.
- Suites (final, all green):
  - `MaintenanceLifecycleTest` (11) — the BR-80 client gate (active lease on THIS property; owner via current ownership; staff on behalf), the BR-81 branch derivation + foreign-workspace refusal, the ST-07 happy path with one history row per move (the submission opens the walk), illegal-transition refusals, reopen with a reason, the reporter-or-staff close gate (third-party refused), the mandatory cancellation reason landing in history + internal update + terminal state, owner/staff reporting paths, the append-only timeline (no `updated_at`; tamper throws), workspace scoping + the composite anchor index.
  - `MaintenanceVisibilityTest` (8) — staff see everything; internal rows NEVER reach the client or owner payloads (value-level assertions); the owner/client flag matrix (hide from owner, client, both — staff always see); only staff flip the flags; the query-level audience filter (`visibleTo`) so new internal rows can never leak.
  - `MaintenanceCostTest` (6) — recording with positive amount, DB-level zero/negative refusal (CHECK-as-trigger), approval stamps + self-approval refusal + double-approval refusal, approved-row immutability (update AND delete throw; the row survives byte-identical), pre-approval corrections legal, the composite anchor.
  - `MaintenanceAuthorizationTest` (6) — the role matrix (Admin/BM/Staff full; Receptionist view-only; Owner/Client no permissions — identity-based portal walk without any permission), the stranger refusal (BR-80), policy `view`/`manage`/`viewOwn` per audience incl. the cross-workspace deny.
  - `MediatedConversationTest` (10) — the lease-context thread (kind mediated, context bound, branch stamped, lease parties + executing staff), idempotent reuse, the no-staff refusal (a branch-less owner request — BR-84), the maintenance-context thread, the context-vocabulary refusal, the AC-9.3 kit-store refusal (owner↔client → 422 validation error on `user_ids`), staff↔client classified mediated and allowed, staff↔staff STAYS internal with the kit 1:1 dedupe + an end-to-end message exchange (kit regression), the composition rule at the service level.
  - `DeliveryLogTest` (5) — the successful attempt (channel/class/context morph, sent_at, NO body anywhere on the row), the failure path (status failed + the transport's reason + null sent_at), each attempt as its own append-only row, the unconfigured-SMS no-op (nothing sent, nothing logged), the full notification pipeline (database row + delivery-logged mail).
  - `RenewalReminderSchedulerTest` (6) — the 45-day lease flags + notifies client + owner, the second sweep dedupes (BR-85), outside-window and non-active leases skip, `--dry-run` touches nothing, and the delivery-logged send recorded on the `lease` context morph.
- Wave-count maintenance: `ProfileRebuildMigrationTest` rolled back 51 migrations after Phase 01; the six R8 migrations extend the wave to 57 (the test's documented arithmetic updated). `EmailTemplateTest`'s seeded-template count 18 → 24 (the three R8 templates seed one row per locale).

## 5. Implementation summary

**Migrations (6, ordered `2026_07_15_*`):** `create_maintenance_requests_table` (anchor + composite RESTRICT/branch/property + composite nullOnDelete lease context + CHECK-as-trigger category/priority/status + triage-board indexes), `create_maintenance_status_history_table` (append-only child), `create_maintenance_updates_table` (visibility CHECK + RESTRICT author + append-only), `create_maintenance_costs_table` (amount CHECK + approval stamps), `add_business_context_to_conversations_table` (additive, kit-safe: kind/context pair/branch; SQLite `down()` rides the table-rebuild dance because DROP COLUMN refuses FK/index columns), `create_notification_delivery_logs_table` (nullable workspace anchor — R8-D5). Verified up → rollback → re-up → rollback → re-up clean.

**Models:** `Maintenance\{MaintenanceRequest (FileOwner + HasFiles + LogsActivity), MaintenanceUpdate, MaintenanceCost, MaintenanceStatusHistory}` — enum casts (4 new enums), `BelongsToWorkspace`, central-connection resolution, append-only guards on updates (throw) and approval-gated immutability on costs; `MaintenanceUpdate::scopeVisibleTo` + `MaintenanceRequest::updatesFor(audience)` + `isPortalParty`; `Chat\Conversation` gained `kind`/`context_type`/`context_id`/`branch_id` (fillable + docblock); `Notifications\DeliveryLog` (the telemetry reader model).

**Services:** `Maintenance\MaintenanceLifecycle` (submit/triage/assign/progress/resolve/reopen/close/cancel + setPortalVisibility + recordCost/approveCost — the exclusive writer with the conditional status claim), `Chat\MediatedConversationService` (forContext/classify/assertStaffIncluded — the BR-84 brain), `Notifications\DeliveryLogger` (sendMail through the raw mailer for MailMessage / PendingMail for Mailable; sendSms stub with the `SmsGateway` contract; the no-body privacy contract).

**Notifications/commands:** `MaintenanceSubmittedNotification`, `PaymentRecordedNotification`, `LeaseRenewalReminderNotification` (database + delivery-logged mail; `deliveryContext()` for the telemetry morph), `Leases\Console\SendRenewalReminders` (`leases:send-renewal-reminders {--dry-run}`, scheduler entry daily 07:30), three mail-template registry slugs with en/no copy.

**Authorization:** `maintenance` module row (files ON, log ON, alias `maintenance_request`), `config/maintenance.php`, `ModuleRegistry::configDefaults`, morph map alias, `config/files.allowed_owner_types += MaintenanceRequest`, three `Gate::policy` registrations (MaintenanceRequest/MaintenanceCost/DeliveryLog), permissions `view maintenance` (Admin/BM/Staff/Receptionist), `manage maintenance` (Admin/BM/Staff), `record maintenance costs` (Admin/BM/Staff) — Owner/Client hold none (identity-based portal).

**Seeders/factories:** 4 factories (composite-FK-safe anchoring + state methods); `MaintenanceDemoSeeder` wired after `FinanceDemoSeeder` — the active lease's client reports, the specialist walks triage→assign→public/internal updates→resolve, the manager approves the specialist's cost; the submission notifications write real delivery-log rows during seeding.

## 6. Quality gates (actual results)

| Gate | Command | Result |
|---|---|---|
| Focused tests | `pest tests/Feature/{Maintenance,Chat/MediatedConversationTest.php,Notifications/DeliveryLogTest.php,Leases/RenewalReminderSchedulerTest.php}` | **54 passed** (33 maintenance + 21) |
| Full suite | `pest` | **1263 passed (5238 assertions)** — baseline 1209 + 54 R8 − 0 regressions; the kit chat suite and the entire R1–R7 set re-proved green |
| Pint | `pint --test` | PASS (783 files; the R8 files auto-fixed, then clean) |
| PHPStan | `phpstan analyse --no-progress` | **0 errors** (28 findings fixed: the non-nullable relation nullsafes, the closure return shapes, the `toMail` method guard, the RuntimeException import, the FQCN closure hint, factory attribute checks) |
| migrate:fresh --seed | dev SQLite | OK — 1 request (resolved), 5 history rows, 3 updates (2 public + 1 internal), 1 cost approved, 11 delivery logs (the R8 submission + the R7 finance walk's payment receipts flowing through the new channel), 0 mediated conversations; zero seeder warnings |
| vue-tsc / vitest / build | — | not re-run — R8 ships no frontend changes (schema-first policy); the full gate set runs in R9 per its assignment |

## 7. Deviation register (carried forward; nothing silent)

R8-D1..D9 — see `maintenance.md` §9 (the planning-matrix permission folds, the assignment-added tables, the one-permission four-eyes, append-only updates, the nullable telemetry anchor, the unselected SMS provider, the schema-first policy, the single reminder send, `is_group` true mediated threads). Carried: UD-01 gated, R2-D5, R3-D7, R6-D7, R7-D4.

## 8. Known limitations / deferred

- No controllers/routes ship for maintenance or mediated chat — the R9-integrated walkthrough drives the services directly, exactly as the R7 walkthrough did with the finance services.
- The availability `under_maintenance` hand-toggle (BR-83) is the owner's listing-surface action (R3's availability model) — R8 only documents the non-automation.
- The delivery-log inspection surface (staff/admin read) is policy-only; the viewer belongs to the dashboard phase.
- The branch staff notification set resolves through the branch_user pivot; a per-branch notification-preference matrix is a later refinement (the kit's notification-preference stack already carries the per-user toggles).

## 9. Delivery

Patch artifacts for R8+R9 are delivered together with the R9 recovery set (the final integrity phase runs the full-gate sweep and the every-phase patch verification — see `download/phase-08-09-final/README.md` once R9 closes). Nothing has been pushed.
