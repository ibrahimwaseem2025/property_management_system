# HOUSING_4_RAAJJE — Decision Register

**Status: authoritative.** This file is the single decision register for the
project. Where any other document (phase logs, audit reports, architecture
supplements, handoff notes) cites a `UD-xx`, `U-xx`, `D-xx` or `PC-xx`
identifier, the meaning and current status recorded **here** prevails. Update
this file when a decision is made; do not fork new registers.

Decisions are recorded with one of five statuses:

| Status | Meaning |
|---|---|
| `OPEN` | Awaiting an owner decision. Do not implement a side effect of it. |
| `APPROVED` | Owner approved; implementation may proceed (cite the approval event). |
| `RESOLVED` | Settled by an approved design, by shipped implementation, or by verified execution evidence. |
| `BLOCKED` | Cannot proceed until an external dependency (provider, credential, owner input) is supplied. |
| `DESCOPED` | Consciously not built; recorded so it is not mistaken for drift. |

---

## 1. UD series — core decisions (consolidated)

| ID | Decision | Status | Basis / resolution |
|---|---|---|---|
| **UD-01** | Branch-level staff authorization (the Branch Manager authority model, ADR-005 `manager_id` + policies) | **APPROVED** (2026-12-19) | UD-01 was the single open gate across R1–R9: all row-level visibility stayed workspace-scoped while the groundwork shipped (denormalised `branch_id` columns, composite branch FKs, service-level branch checks, deny-by-default ledger scopes — R2-D1 through R7-D9). Approved for implementation by the owner tasking that assigned the W2 phase (H2.1/H2.2) with the full model: shared `BranchAccess` service, deny-by-default for unassigned/branch-less staff, unrestricted authorized administrator access preserved, identity-based Owner/Client access preserved, all restriction server-side. Implementation tracked as H2.1/H2.2. |
| **UD-03** | Management-fee model | **RESOLVED** | Absorbed by U5: fee terms live on the management agreement (`fee_type`/`fee_value`); there is no universal percentage. `management_fees` rows FK the agreement that authorises them. |
| **UD-06** | Lease four-eyes approval | **RESOLVED** | Implemented in R6 (`LeaseLifecycle::approve`, the BR-52 approval stamp with the four-eyes check and self-approval prevention; R6-D2 vocabulary mapping). |
| **UD-10** | Council registration reference on property registrations | **RESOLVED** | Optional — `council_registration_ref` is nullable (`FINAL-INTEGRATED-SCHEMA.md`, property registrations). |
| **UD-11** | SMS provider selection | **BLOCKED** (owner must select a provider) | `SmsGateway` contract and `DeliveryLogger::sendSms` are wired and log identically to mail; with no provider bound nothing is attempted — no send, no log row (R8-D6). **Identifier conflict resolved:** `UD-11` designates only the SMS-provider decision. Row 11 of the Dec-10 master-audit §10 table ("prototype status") is a table row, not a UD identifier — its source is UD-19. Cite UD-11 for SMS only. |
| **UD-17** | Owner-insight anonymisation threshold | **RESOLVED** (model shipped) | Owner-facing aggregates disclose only above the minimum cohort threshold: the `viewing_feedback_min_responses` app setting (default 3). Enforced by `OwnerInsightsQuery` (`$disclosed = $responseCount >= $threshold`); any HTTP exposure (H3.3b) must respect it, together with AR-13 tenant anonymisation. |
| **UD-18** | Equipment demo module disable | **OPEN** | ADR-015 recommends disabling the demo module now. It is retained enabled as the reference `FileOwner` implementation until the owner confirms the disable (a module-registry flip, not a code change). |
| **UD-19** | Prototype approval status (AR-36) | **OPEN** | Prototype approval is evidenced nowhere in the project records. Prototype-only features stay descoped (see §3) until the owner approves them, with or without corrections. |

---

## 2. U-register (U1–U22, carried from `SCHEMA-RECONCILIATION.md` §9)

| ID | Decision | Status |
|---|---|---|
| U1 | Client `sex` collection (BR-15 safeguards) | OPEN — column withheld; additive later |
| U2 | Client minimum-age rule | OPEN |
| U3 | MFA scope (Admin/BM only as built vs all staff as documented) | OPEN |
| U4′ | Seeded islands/local areas are the authoritative preference/coverage vocabulary | RESOLVED — geography seeds ship the data (supersedes U4 districts list) |
| U5 | Management-fee model — rate source is the agreement (`fee_type`/`fee_value`), no universal % | RESOLVED — schema carries the agreement terms (absorbs UD-03) |
| U6 | Registration UX / capture fields | OPEN |
| U7′ | `preferred_islands` parse maps onto seeded `islands` | RESOLVED — re-targeted by design |
| U8 | Role naming / Editor's `manage branches` / seeder idempotency | OPEN |
| U9 | Branch `code`/`phone`/`email` columns | OPEN (optional; prototype descope list §3) |
| U10 | Client identity-document capture timing | OPEN — registry structure ready |
| U11 | Client sensitive-field tier (DOB exposure) | OPEN |
| U12 | Phone-verification mechanism | OPEN |
| U13/U16 | Retention, legal basis, erasure authority | OPEN |
| U14 | Prototype descope list (marketplace, tickets, sentiment…) | OPEN — list maintained in §3 |
| U15 | Multi-owner properties | **CLOSED** — approved scope requires `property_ownerships` history + multiple owners (shipped R2) |
| U17 | Confirm database state before migrations run | RESOLVED (execution) — 2026-12-19 `migrate:fresh --seed` verified on a disposable PostgreSQL 17.5 scratch database (`docs/updates/2026-12-19-postgresql-17-verification.md`); production data remains owner-controlled |
| U18 | PC register remainder (PC-01 age, PC-02 registering branch, PC-05 fee, PC-07 pre-approval visibility) | OPEN |
| U19 | Git history reconciliation | RESOLVED → D-2 (`docs/updates/2026-12-19-repository-reconciliation.md`) |
| U20 | Equipment demo disable | OPEN = UD-18 |
| U21 | Remove legacy rental-requirement columns from `client_profiles` once `client_preferences` is proven | OPEN — additive cleanup only after the preference surface is proven in HTTP use |
| U22 | `identity_registry.issuing_country_id` populate-now confirmation | OPEN (trivial) |

---

## 3. Prototype descope list (U14 / C10–C15, pending UD-19)

The prototype introduced features that have **no approved requirement**. They
stay out of the system until UD-19 is resolved:

tickets/disputes, import/export, role upgrade, **public marketplace (see
D-4)**, branch phone/email columns (U9), sentiment analysis, contractors,
owner cost-approval.

---

## 4. D series — roadmap and remediation decisions

| ID | Decision | Status | Basis |
|---|---|---|---|
| **D-1** | UD-01 approval event | **APPROVED** 2026-12-19 | The owner tasking assigned the W2 phase (H2.1) with the complete branch-authorization model. See UD-01. |
| **D-2** | Canonical repository reconciliation | **RESOLVED** 2026-12-19 | Canonical line = `origin/dev` @ `a4234f3`; the local test-first branch `bf67aeb` is fully superseded content-wise (all 9 divergent files are older variants of the remediated versions) and is preserved untouched, with a recommended archive tag. Full evidence and the no-force-push workflow: `docs/updates/2026-12-19-repository-reconciliation.md`. Resolves U19 and master-audit §10 item 13. |
| **D-3** | Documentation-authority register | **RESOLVED** 2026-12-19 | `docs/decisions/DECISIONS.md` (this file) is the authoritative decision register; dangling `docs/IMPLEMENTATION-ROADMAP.md` references were repointed to the superseding documents; `.kilo/plans` implementation notes relocated to `docs/updates/`. |
| **D-4** | Public marketplace | **DESCOPED** | The prototype "public marketplace" is on the U14 descope list (§3). Listing discovery follows the shipped R3 search-visibility rules (publication gate + search-visibility flag + lapsed `expires_at` exclusion); any client discovery surface (H3.1c) is built on those rules — no new unauthenticated marketplace surface. |
| **D-5** | G-0 AppSetting cache remediation | **RESOLVED** 2026-12-19 | `AppSetting::current()` ships a `CACHE_VERSION`-stamped payload with per-key presence validation (`isUsableCachePayload`): stale entries missing keys are forgotten and reloaded from the database; legitimate `null`s survive; write-through invalidation unchanged. Recorded with test coverage in `docs/updates/2026-12-19-g0-postgresql-remediation.md`. |
| **D-6** | PostgreSQL remediation family | **RESOLVED** 2026-12-19 | Anchor migration `2026_06_11_000150` (ordering fix for the 42830 restart-loop defect), idempotent `100100`, dual-engine partial unique indexes, `ProfileBackfillValidator` `havingRaw` (42703), Pulse cache configuration. Recorded with live PG 17.5 execution evidence in `docs/updates/2026-12-19-g0-postgresql-remediation.md` and `docs/updates/2026-12-19-postgresql-17-verification.md`. |
| **D-7** | Composite-FK engine policy | **RESOLVED** | (a) PostgreSQL carries real composite workspace FKs (shipped across R2–R9); (b) where SQLite cannot express a constraint, the registered-deviation pattern R-09 applies: partial index where supported + identical service-layer check + tests on both engines; (c) children without a `workspace_id` column are excluded under the R9-D2 doctrine (pure cascade children — isolation rides the parent chain); (d) no migration may weaken an existing constraint. |
| **D-7b** | H1.4 SQLite deviation path | **RESOLVED** | The SQLite registered deviation (R9-D1 exception list) is preserved as-is; PostgreSQL-side verification and any hardening additions are driver-guarded so SQLite behaviour and history are untouched. |
| **D-8** | PostgreSQL preference deletion semantics | **RESOLVED** (verified live 2026-12-19) | `match_runs` and `property_matches` declare composite FKs to `client_preferences (workspace_id, id)` with `ON DELETE SET NULL`. Because the children's `workspace_id` is NOT NULL, PostgreSQL refuses to delete a preference row that is still referenced (live evidence: `ERROR: null value in column "workspace_id" of relation "match_runs" violates not-null constraint`); unreferenced preferences delete cleanly. The effective behaviour on **both engines** is *delete-blocked-while-referenced*. This is accepted as the guard: the service layer must not hard-delete a referenced preference. No schema change was made (no unnecessary migration). |

> Entries D-2/D-3/D-4/D-5/D-6/D-7/D-7b/D-8 of the Dec-10 interim roadmap that
> are not restated above had their subjects absorbed by the consolidated
> UD/U entries and the remediation records; do not cite the interim roadmap —
> cite this register.

---

## 5. Source traceability

- Approved schema/design: `docs/database_schema/FINAL-INTEGRATED-SCHEMA.md`, `docs/database_schema/SCHEMA-RECONCILIATION.md`.
- Phase execution record: `docs/phases/*/PHASE-LOG.md` (deviation registers R*-D*).
- Role model: `docs/architecture/03-role-model.md`.
- Requirement layers: assignment → AR/BR/SEC/FR registers (traceability matrix in `docs/phases/phase_09_validation/`).
- Remediation history: `docs/updates/` (G-0, PostgreSQL, reconciliation, test-coverage records).
- Prior audit context (historical): Reports A–G (Dec-10 audit package, external).
