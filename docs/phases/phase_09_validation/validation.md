# validation.md — Final integrity and integration validation (Phase R9, HOUSING_4_RAAJJE)

**Status:** implemented (branch `phase08-r8-r9-maintenance-validation`, validation suites `48a6a4f`, docs: this commit)
**Implements:** assignment Phase R9 — the integrated walkthrough, the integrity sweep, the full gate set, the docs status pass (C16) and the recovery artifacts
**Companion:** `PHASE-LOG.md` (evidence + R9 deviations) · `traceability-matrix.md` (FR/AR/BR rows → tables/services/tests)

---

## 1. What this phase proved

That the schema works as ONE system. Two new suites close the loop: the **integrated walkthrough** drives a second owner's property through every real pipeline in one test — registration → approval → listing → inquiry → viewing → feedback → application → lease → signatures → activation → schedules → payments → allocations → deposit → fee → payout → maintenance — asserting the cross-domain invariants at every seam; the **integrity sweep** proves the database's promises at the ENGINE level — the FK action matrix by raw deletes, the anchor/composite doctrine by schema introspection, the partial uniques by duplicate inserts, the orphan freedom across every declared FK edge, and the index sanity by EXPLAIN on the hot paths.

## 2. The integrated walkthrough (IntegratedWalkthroughTest)

Seeds the FULL demo dataset (`DatabaseSeeder` — the assignment §5 story, including the R8 slice), then builds a second property with real people and real walks:

- **Owner onboarding** through the real `ProfileLifecycle::verifyOwner` (a PENDING profile activates).
- **Registration** draft → submit → review → **approve** — the approval transaction creates the property + unit + 100% ownership, stamps `approved_property_id`, and derives the branch.
- **Listing** published → `available`.
- **Inquiry** (portal, identified to client-2) → new; the **viewing** schedule CONVERTS it (§7.3.1); escort assigned; completed with the BR-44 interested flag; feedback upserted with the owner summary.
- **Application** → review → approved (the listing flips `reserved`).
- **Lease** draft → manager approval → freeze → document v1 → dual signatures → **activation**: lease `active`, listing `rented`, application `converted_to_lease`, 13 schedules + the deposit container born inside the activation transaction (the R7 seam).
- **Money walks**: advance receipt allocated (schedule `settled` — settlement is DERIVED, BR-73); deposit received (cached totals = Σ movements); month-1 receipt allocated; the fee refuses LOUDLY without an agreement (U5) then computes 7.5% of the period's net cash (1800.00 on 24000.00); the payout walks calculated → **approved** with items reconciled (gross 24000 = advance + month-1; net 22200).
- **Maintenance** over the active lease: submit → triage → assign → public + internal updates → resolve → reporter-confirms close; the cost is recorded by the specialist and approved by the manager (four-eyes).
- **Invariants asserted**: the rented listing; the derived settlement; the deposit ledger identity; the fee/payout arithmetic + item reconciliation; the payout + lease append-only status histories; the activity-log subjects for the lifecycle domains; BR-82 (the internal note never reaches the client payload); BR-81 (the submission notification reached the owner, never the reporter).

The second test pins the R8 slice of the seeded dataset itself: the demo's client-reported RESOLVED plumbing request with internal + public updates and one approved cost, and the delivery telemetry the real walks wrote (`notification_delivery_logs` populated by seeding).

## 3. The integrity sweep (tests/Feature/Integrity/)

| Suite | What it proves |
|---|---|
| `ForeignKeyActionMatrixTest` (8) | Raw DELETE against the matrix: a lease carrying money is refused; a property with leases/requests/ownership refused; payments survive raw deletes (append-only at the ENGINE); maintenance children cascade; RESTRICT actor paths (reporter, recorder) refuse; the workspace anchor cascades its tenant rows; client profiles under leases refuse |
| `AnchorCoverageTest` (3) | EVERY workspace-scoped business table (R1–R8, manifest-driven via PRAGMA) carries `UNIQUE(workspace_id, id)`; every cross-entity FK to an anchored parent is COMPOSITE (with the recorded R9-D1 exceptions); the branch-scoped tables carry composite branch FKs |
| `PartialUniqueIntegrityTest` (6) | All 8 partial uniques exist WITH their WHERE clauses in the live schema (a plain unique would break the void/recreate walks); duplicate live-lease, duplicate external-reference receipt, duplicate live schedule and duplicate live payout all refused at the ENGINE. Dual-engine: the partial uniques ship IDENTICAL statement text on SQLite and PostgreSQL (the R6 BR-54 doctrine) — proving the SQLite index real + refusing duplicates proves the pattern |
| `OrphanCheckTest` (2) | Zero orphaned rows across EVERY declared FK edge of the seeded dataset (PRAGMA-driven — new edges are swept automatically); every composite child row sits on its parent's workspace (the anchor rule on real rows) |
| `IndexSanityTest` (6) | EXPLAIN QUERY PLAN on the hot paths — the maintenance triage board, the mediated-context lookup, delivery-log reads, per-lease ledger reads, the schedule due-date sweep, the listing availability scan — every one SEARCHes through an index, none SCANs a populated table |

**PostgreSQL note (honest):** the sandbox test driver is SQLite; the PostgreSQL statements ship in the migrations with identical text and driver guards, but were not executed on a live PG 17 server in this environment — recorded as an environmental limitation, not a green claim.

## 4. Full gates (actual results)

| Gate | Command | Result |
|---|---|---|
| Complete Pest suite | `pest` | **1289 passed (5323 assertions), 0 failures** — the R7 baseline 1209 + 54 R8 + 26 R9 |
| Pint | `pint --test` | PASS — 790 files |
| PHPStan | `phpstan analyse --no-progress` | 0 errors |
| vue-tsc | `npx vue-tsc --noEmit` | clean (exit 0) |
| Vitest | `npx vitest run` | 252 passed (53 files) |
| Production build | `npm run build` | OK (the kit's known chunk-size warning only) |
| migrate:fresh --seed | dev SQLite | OK — zero warnings; the R9 anchors in place |

## 5. Docs status pass (C16)

- **Data dictionary** — every implemented table carries its phase rewrite inside its domain doc (§2 properties, §3 analog listings, §4 acquisition analog, §5 viewings, §6 leases, §7 finance, §8 maintenance incl. the §1.2 conversations extension and the delivery-log telemetry). The planning docs' `[TARGET]` rows are all `[PHASE-n]`-resolved or explicitly deferred (`inquiries` = the R4 client_inquiries table; `inquiries` as a separate receptionist log absorbed there).
- **Physical schema / status flags** — the migration ledger stands at 58 post-Phase-01 waves; `ProfileRebuildMigrationTest` replays the WHOLE forward path over legacy rows every run (the rollback wave count is phase-tracked in the test's own comment).
- **Domain model** — the phase docs are the domain chapters (`docs/phases/phase_NN_*/`), each with its job story, lifecycle, authorization matrix and deviation register.
- **Deviation registers** — every phase's register is closed or carried: UD-01 (branch-level authorization) is the ONE open gate, carried D1 through D8 lineage; R9-D1 (single-column FK edges) and R9-D2 (the pure-cascade-children doctrine) are new — see the PHASE-LOG.
- **Phase-plan re-baseline** — the delivered reality is R1..R9 as implemented on this branch lineage (26 → 30 commits over `origin/dev`), with the dashboard phase (FR-40/AR-30/BR-28/BR-87 surfaces + the staff/owner/client UI) as the single recommended next workstream.
- **Recovery artifacts** — the full PHASE.patch/PHASE.bundle set for every phase (Phase-01 → R9), verified restorable in sequence onto `origin/dev` `c16b7ac` — see the delivery README in `download/phase-08-09-final/`.

## 6. Recommended next workstream

The **dashboard phase** (the planning roadmap's Phase 10): staff triage boards, the owner earnings dashboard, the client portal finance/maintenance surfaces, the mediated-chat surface, the delivery-log viewer, and the branch reports (FR-40/AR-30) — every one rides a backend contract that already exists (policies, permissions, `scopeVisibleTo`/`updatesFor`, `OwnerStatementPayload`, `MediatedConversationService`). After that: the UD-01 `BranchAccess` landing and the deferred schedulers (`expire()` runner, lease-end deposit settlement).
