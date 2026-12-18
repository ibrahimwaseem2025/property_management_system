# maintenance.md — Maintenance and communication (Phase R8, HOUSING_4_RAAJJE)

**Status:** implemented (branch `phase08-r8-r9-maintenance-validation`, test-first checkpoint `f6d4d86`, implementation `b73d7fa`, docs: this commit)
**Implements:** assignment Phase R8 (maintenance requests + status history + updates + costs, conversations business context, notification delivery logs), data-dictionary §8 rewrite (the planning §8.1/§8.2 rows + the assignment's added tables), §1.2 conversations extension, WF-09/WF-10, ST-07, BR-80/81/82/83/84/85/86, UC-17/18/19, roadmap §R8
**Companion:** `PHASE-LOG.md` (evidence + deviations R8-D1..D9) · kit chat regression: the entire pre-R8 suite re-proved green (1263 tests)

---

## 1. What this phase built

The repair pipeline and the communication layer that rides it: a client or owner reports an issue against a property they are contractually tied to (BR-80), the request lands on the PROPERTY's branch (BR-81) and notifies the branch staff and the owners; staff triage, assign and progress it through the ST-07 states with a two-visibility timeline (BR-82: internal notes never reach a portal payload — the filter lives IN the query); resolution carries mandatory notes and the reporter confirms the close. Repair costs are recorded by one staff member and approved by another (four-eyes at the service level), after which they are immutable at the model level. The kit chat gains the BR-84 mediated layer: business-context threads on `conversations.kind='mediated'` whose participants resolve FROM the context, always including staff — and the kit's own conversation store now refuses any owner↔client private chat (AC-9.3). Outbound communication (the BR-85 events: maintenance submitted, payment recorded, lease renewal reminder) goes through `DeliveryLogger`, which wraps the mail sending and writes the append-only `notification_delivery_logs` — envelope metadata only, never bodies.

| Table | Disposition | Purpose |
|---|---|---|
| `maintenance_requests` | NEW (W+B, anchor) | The ST-07 record: reporter, category/priority, branch derivation, portal flags, photos via FileOwner |
| `maintenance_status_history` | NEW (W) | Append-only ST-07 walk (composite child FK CASCADE) |
| `maintenance_updates` | NEW (W) | BR-82 timeline: public/internal rows, append-only, transition log |
| `maintenance_costs` | NEW (W) | Repair-invoice rows: recorded → approved → immutable |
| `conversations` | EXTENDED (kit, additive) | `kind` internal/mediated + `context_type`/`context_id` + `branch_id` (§1.2) |
| `notification_delivery_logs` | NEW (telemetry) | Delivery attempts: channel, recipient, class, context, outcome, failure reason — no bodies |

No staff/portal UI ships in R8 (schema-first policy, the R6-D7/R7 precedent): the lifecycles are exercised by the tests and the demo seeder; the triage board, portal reporting and mediated-chat surfaces belong to the dashboard phase. The policies, permissions, `updatesFor(audience)` payload shaper and `MediatedConversationService` are those surfaces' entire backend contract.

## 2. Job story

> When a tenant reports a leaking sink, the request must land with the branch that manages the property and immediately reach the branch staff and the owner — but only through channels that are recorded. As staff work the repair, every progress note they mark internal must be invisible to the tenant and the owner no matter how the payload is composed, while the public ones flow to both. When the plumber's invoice arrives, one staff member records the cost and a different one approves it; after that stamp the amount can never be quietly rewritten. And when the tenant and the owner want to talk to each other about the repair, they can only ever do it inside a thread where a staff member reads everything — never in a private one.

## 3. Data dictionary §8 (the maintenance rewrite — the R8 tables)

### 3.1 `maintenance_requests` — scope W + B
`id` PK · `workspace_id` FK→workspaces CASCADE · `branch_id` unsigned bigint — **composite RESTRICT FK** onto branches (BR-81: derived from the property at submission; never staff-adjusted) · `property_id` unsigned bigint — **composite RESTRICT FK** onto properties · `lease_id` unsigned bigint NULL — **composite FK → leases nullOnDelete** (the active-lease context of a client report; owner/staff reports carry none — same de-facto semantics as the R6 `leases.application_id` composite SET NULL: the anchor column is NOT NULL, so a parent delete is refused) · `reported_by_user_id` FK→users RESTRICT (client/owner/staff per BR-80) · `category` varchar(20) — CHECK enum(`plumbing|electrical|appliance|structural|furniture|other`) · `priority` varchar(10) default `normal` — CHECK enum(`low|normal|high|urgent`) · `title` varchar(160) NOT NULL · `description` text NOT NULL · `status` varchar(15) default `submitted` — CHECK enum ST-07 (`submitted|triaged|assigned|in_progress|resolved|closed|cancelled`) · `assigned_to_user_id` FK→users SET NULL · `triaged_at`/`resolved_at`/`closed_at` timestamp NULL · `resolution_notes` text NULL · `is_owner_visible`/`is_client_visible` boolean default true (the portal narrow flags — assignment) · timestamps. **No soft delete** — closed/cancelled are terminal; the history and updates keep the walk.

**Keys:** anchor `UNIQUE(workspace_id, id)`. **Indexes:** (workspace_id, branch_id, status, priority) — the triage board; (workspace_id, property_id); (workspace_id, lease_id); (status). CHECK-as-trigger dual-engine pattern (R2-D5) for category/priority/status.

**Photos:** UC-17's report photos ride the kit file system — `maintenance_request` is a FileOwner (morph alias registered; `config/files.allowed_owner_types += MaintenanceRequest`); `canManageFiles` = `manage maintenance` (+ super-admin/`manage all files`), `canViewFiles` extends to `view maintenance` + the identity parties.

### 3.2 `maintenance_status_history`
`id` PK · `workspace_id` FK→workspaces CASCADE · `maintenance_request_id` unsigned bigint — **composite FK → maintenance_requests CASCADE** (the R3-D7 child doctrine) · `old_status` varchar(15) NULL · `new_status` varchar(15) NOT NULL · `changed_by_user_id` FK→users SET NULL · `reason` text NULL (the mandatory cancellation reason lands here) · `created_at` (append-only — no updates, no `updated_at`). Anchor `UNIQUE(workspace_id, id)`; index (workspace_id, maintenance_request_id, created_at). Written exclusively by `MaintenanceLifecycle`; the SUBMISSION opens the walk (old_status NULL → submitted), then one row per move.

### 3.3 `maintenance_updates`
`id` PK · `workspace_id` FK→workspaces CASCADE · `maintenance_request_id` — **composite FK CASCADE** · `author_user_id` FK→users RESTRICT (a staff departure must not erase the narrative) · `visibility` varchar(10) default `public` — CHECK enum(`public|internal`) (BR-82) · `from_status`/`to_status` varchar(15) NULL (the transition a note accompanied) · `body` text NOT NULL · `created_at` only. **Append-only at the model level** — updating or deleting throws; `PRAGMA`-verified no `updated_at` column. Anchor `UNIQUE(workspace_id, id)`; index (workspace_id, maintenance_request_id, visibility, created_at).

**The BR-82 payload contract (two layers):** `MaintenanceUpdate::scopeVisibleTo(query, audience)` filters IN the query — `staff` sees everything, `owner`/`client` audiences get `WHERE visibility = 'public'`, so no future query can accidentally leak an internal row; `MaintenanceRequest::updatesFor(audience)` rides on top and returns EMPTY for owner/client when the request's `is_owner_visible`/`is_client_visible` flag is off. The flags narrow WHO sees the request at all; they can never RELAX the update visibility.

### 3.4 `maintenance_costs`
`id` PK · `workspace_id` FK→workspaces CASCADE · `maintenance_request_id` — **composite RESTRICT FK** · `recorded_by_user_id` FK→users RESTRICT · `amount` decimal(12,2) — CHECK > 0 (dual-engine) · `description` varchar(255) NOT NULL · `vendor`/`reference` varchar NULL · `approved_by_user_id` FK→users RESTRICT + `approved_at` timestamp NULL · timestamps. Anchor `UNIQUE(workspace_id, id)`; index (workspace_id, maintenance_request_id).

**Approval = the immutability line:** recording requires a positive amount + description; approval is service-gated (the recorder cannot approve their own row — four-eyes; super-admin or workspace staff only). Once stamped, the MODEL refuses every update and delete (the `booted()` guards — the payments discipline applied to a correctable-until-approved row). Before approval the row stays correctable.

### 3.5 `conversations` — the §1.2 extension (additive, kit-safe)
`kind` varchar(12) default `internal` — enum(`internal|mediated`): a mediated thread involves an owner or client plus ≥1 staff who can read everything (BR-84) · `context_type` varchar(30) NULL + `context_id` unsigned bigint NULL — indexed as a pair; the morph vocabulary is `property`, `application`, `lease`, `maintenance_request` (stored as the morph-map alias) · `branch_id` FK→branches SET NULL (the supervising branch). **No workspace column** — conversations live on the central connection and their tenancy rides the participants (kit doctrine). The kit's own 1:1/group chats stay `internal` and behave byte-identically (the whole pre-R8 chat suite is part of the regression set).

### 3.6 `notification_delivery_logs` — the UC-19 telemetry
`id` PK · `workspace_id` FK→workspaces CASCADE NULL (platform-level deliveries have none — R8-D5) · `recipient_user_id` FK→users SET NULL (the audit survives the recipient's anonymisation) · `channel` varchar(20) default `mail` · `notification_class` varchar(150) NULL · `context_type`/`context_id` (the triggering business record, morph alias) · `status` varchar(12) default `sent` — CHECK enum(`sent|failed`) · `attempts` smallint default 1 · `failure_reason` text NULL (the transport's own message — never user content) · `sent_at` timestamp NULL · `created_at` only (append-only: each attempt is its own row).

**Privacy contract:** no message bodies, no rendered HTML, no template variables. The row is written once by `DeliveryLogger`; a retry is a NEW row. Indexes (workspace_id, created_at), (recipient_user_id, created_at), (context_type, context_id), (status, created_at).

## 4. The ST-07 lifecycle (as implemented)

```
submit ──→ submitted ──triage──→ triaged ──assign──→ assigned ──progress──→ in_progress ──resolve──→ resolved ──close(reporter confirm)──→ closed
                └─cancel(reason)──→ cancelled     └─cancel(reason)──→ cancelled                            └─reopen──→ in_progress
```

`MaintenanceLifecycle` is the EXCLUSIVE writer: every move validates the exit set, claims the status conditionally inside a transaction (two concurrent actors race on the status column — exactly one write survives), stamps the timestamps, writes the history row and posts the transition note where one was supplied. Resolution notes are MANDATORY; the cancellation reason is mandatory (ValidationException — the app's 422 convention) and lands in BOTH the history row and an internal update; close requires the reporter or managing staff (the UC-17 "reporter confirms" walk); cancelled and closed are terminal. BR-86: the request is an activity-log subject (`maintenance_request` alias) — every status/flag change is audited.

## 5. The BR-84 mediated layer

- **Composition rule:** a user is an EXTERNAL party when they hold an owner/client profile (portal identity); STAFF is a super-admin or a user without any portal profile. A conversation needs ≥1 staff participant — `MediatedConversationService::assertStaffIncluded` is the gate, and `classify(creator, others)` stamps `kind` ('internal' for staff-only — byte-identical kit behavior — 'mediated' when portal parties are in).
- **The kit store guard:** `ChatController::store` classifies every composition and REFUSES external-only sets with a 422 validation error on `user_ids` — AC-9.3 (no private owner↔client thread) enforced at the only door there is. Mixed compositions stamp `mediated`; staff↔staff stays `internal` with the same 1:1 dedupe as before.
- **Context threads:** `forContext(context, actor)` resolves the participants FROM the context (lease → its owner party + client party + executing staff; maintenance request → reporter + assignee + branch staff + visible owners; property → current owners + branch staff; application → client + reviewer), refuses contexts outside the vocabulary and compositions without staff, creates/reuses ONE thread per (context_type, context_id) — `is_group` true so the kit's 1:1 dedupe never latches onto a mediated thread — and stamps the context's branch for supervision.

## 6. The BR-85 notification events and the delivery log

| Event | Trigger | Recipients | Template slug |
|---|---|---|---|
| Maintenance submitted | `MaintenanceLifecycle::submit` | branch staff + current owners (never the reporter) | `maintenance-submitted` |
| Payment recorded | `PaymentRecorder::record` (plain receipts only) | lease's client + owner (never the recorder; the owner copy names the property, never the tenant) | `payment-recorded` |
| Lease renewal reminder | `leases:send-renewal-reminders` daily sweep (07:30) | lease's client + owner — ONCE per lease (`renewal_reminder_sent_at` is the dedupe key, set by `LeaseLifecycle::flagRenewalReminder`) | `lease-renewal-reminder` |

All three ride `via() = ['database', DeliveryLoggedMailChannel::class]`: the database channel is the in-app bell row, the delivery-logged channel delegates to `DeliveryLogger::sendMail` — which sends through the raw mailer (the framework MailChannel mechanics for a MailMessage, `PendingMail` for a Mailable) inside try/catch and writes the delivery-log row either way. The scheduler entry carries a `--dry-run`. `DeliveryLogger::sendSms` exists and logs like mail, but with no provider bound (planning UD-11 still open) the channel is simply not attempted — nothing sent, nothing logged (R8-D6).

## 7. Authorization matrix (as implemented)

| Action | Admin | Branch Manager | Staff/Specialist | Receptionist | Owner | Client | Gate |
|---|---|---|---|---|---|---|---|
| View requests/updates | A | B | B | R | own | own | `view maintenance` / `viewOwn` identity |
| Submit (portal) | — | — | on behalf | — | own property | own active lease | BR-80 identity, NOT a permission |
| Triage/assign/update/close | A | B | B | — | — | — | `manage maintenance` |
| Portal visibility flags | A | B | B | — | — | — | staff actor (service-level) |
| Record costs | A | B | B | — | — | — | `record maintenance costs` |
| Approve costs | A | B | B | — | — | — | `record maintenance costs` + four-eyes (no self-approval) |
| Mediated messaging | A | B | B | R | own context | own context | participation + BR-84 composition |
| Read delivery logs | A | B | B | — | — | — | staff/admin only (`DeliveryLogPolicy`) |

The Receptionist keeps the matrix's R (read) and nothing more; portal users hold NO maintenance permission — their surface is identity-based (`viewOwn`: reporter / current owner / active-lease client). Policy `manage`/`view` are workspace-scoped with the deny-by-default cross-workspace refusal; the four-eyes rule is a SERVICE invariant (the same lane records and approves, but never the same person) — the R7 payouts pattern with one permission fewer.

## 8. Seeded dataset (MaintenanceDemoSeeder)

Wired after `FinanceDemoSeeder` in `DatabaseSeeder`. The ACTIVE Malé lease's client reports a high-priority plumbing issue through the REAL walks: submit (BR-80 client gate + BR-81 notify — the submission itself now writes the delivery logs the finance walk already created rows for) → triage with a public note → self-assign → one PUBLIC and one INTERNAL progress note → resolve with mandatory notes → cost `850.00` recorded by the specialist and APPROVED by the manager (no self-approval). Idempotent (`MaintenanceRequest` existence guard); zero warnings on a clean `migrate:fresh --seed`.

## 9. Blueprint deviation register (for owner review)

- **R8-D1 — the planning matrix's `submit maintenance` and `use mediated chat` permissions are folded.** The assignment's R8 permission list is authoritative (3 permissions); portal submission is identity-based (BR-80) and mediated access is participation-based, so neither needs a permission row. The Receptionist keeps the matrix's read (R) and loses the planning matrix's front-desk submit (B) — a `manage maintenance` holder raises on-behalf requests instead. Recorded, not silent.
- **R8-D2 — the assignment adds tables the planning §8 never had.** `maintenance_status_history` and `maintenance_costs` exist only in the assignment's migration list (the planning DD §8.1/§8.2 lacked them); the planning matrix's `is_owner_visible`/`is_client_visible` portal flags and the assignment's delivery-log table round it out. This doc IS the §8 rewrite to the implemented shape.
- **R8-D3 — cost approval rides ONE permission with a service-level four-eyes.** The assignment lists no `approve maintenance costs`; the recorder cannot approve their own row, and approved rows are model-level immutable. A separate approval permission is a one-line change if the owner wants the lane split later.
- **R8-D4 — updates are append-only** (created_at only; update/delete throw) — the UC-17 "timeline preserved" postcondition taken literally; the payments discipline applied to a narrative row.
- **R8-D5 — delivery logs carry a NULLABLE workspace_id.** Platform-level deliveries (admin messages, password resets) have no workspace; the telemetry table is operational, not a business record. Anchor `UNIQUE(workspace_id, id)` is deliberately absent.
- **R8-D6 — the SMS provider is still unselected (planning UD-11).** `DeliveryLogger::sendSms` + the `SmsGateway` contract are wired and log identically, but nothing attempts SMS until a provider binds; unconfigured = no send, no log row.
- **R8-D7 — schema-first, no controllers/UI** (the R6-D7/R7 precedent): the triage board, portal reporting form, mediated-chat surface and delivery-log viewer belong to the dashboard phase; the policies + `updatesFor` + `MediatedConversationService` are their entire backend contract.
- **R8-D8 — ONE renewal reminder per lease, not one per window.** BR-85 names the 60/30-day windows; the R6-documented dedupe walk (the single `renewal_reminder_sent_at` stamp) sends at the FIRST window crossing and never again — the R6 suite's own assertion, now scheduler-driven.
- **R8-D9 — mediated threads are `is_group` true.** They are context-owned, not personal 1:1 chats; the kit's `findDirectBetween` dedupe must never latch onto one. `kind` — not `is_group` — is the mediated axis.
- **Carried from R2–R7:** UD-01 gated (branch-level authorization; the composite FKs stand ready), R2-D5 (CHECK-as-trigger dual-engine — category/priority/status/visibility/amount), R3-D7 (composite child FK doctrine — all four new tables), R6-D7/R7 (schema-first), R7-D4 (the append-only guard discipline — updates + delivery logs).
