# PHASE-LOG — Phase R9: Final integrity and integration validation (HOUSING_4_RAAJJE)

Branch: `phase08-r8-r9-maintenance-validation` · Base: the R7 tip (`982c271`) — R8 rode the same branch per the user's "final 8 and 9 together" instruction · Validation: commit `48a6a4f` · Docs + recovery: this commit

## 1. Objective

Phase R9 per the assignment: prove the whole schema works as one system and freeze the design into the docs — the integrated walkthrough test (seeding the full demo dataset and driving R1→R8 end to end), the integrity sweep (FK action matrix by raw inserts/deletes, anchor + composite-FK coverage, the partial-unique dual-engine re-run, orphan checks, EXPLAIN index sanity), the FULL gate set (Pest + Pint + PHPStan + vue-tsc + Vitest + production build + `migrate:fresh --seed`), the docs status pass (C16: re-baseline, deviation closure, the traceability matrix mapping the assignment FR/AR/BR rows → tables/services/tests, the phase-plan re-baseline), and the recovery artifacts (the full PHASE.patch/PHASE.bundle set for every phase, verified restorable in sequence).

## 2. What the validation FOUND (and what was done about it)

The integrity sweep was not a rubber stamp — it surfaced four real anchor gaps the earlier phases' migrations had omitted while their own phase docs claimed the anchor (the R6 doc asserts it for `lease_parties` verbatim):

- `property_registration_history` (R2), `property_matches` (R4), `lease_parties` (R6), `lease_signatures` (R6) — all workspace-scoped, none anchored.

**Correction (additive, zero-risk):** migration `2026_07_20_000000_add_missing_workspace_anchors` adds `UNIQUE(workspace_id, id)` to the four tables — `id` is the PK, so the index only makes the doctrine explicit. The sweep also exposed single-column FK edges to anchored parents (`registration_history → registrations`, `matches → several parents`, `parties/signatures → leases/documents`, plus the pure-cascade preference/feedback-reason children that carry NO workspace_id by design) — converting those requires SQLite table rebuilds and is **recorded as R9-D1**, not silently rewritten; the writers are lifecycle-exclusive and stamp workspace_id consistently, which the orphan + workspace-drift sweeps prove on the seeded rows.

The walkthrough also validated the R8 surface against the real services for the first time end to end: the BR-80 client gate, the BR-81 notification fan-out, the BR-82 payload shaping, the U5 loud no-agreement fee refusal, the four-eyes cost approval, and the R6 activation seam carrying the whole R7 ledger — all exercised in one walk with no seams left.

## 3. The suites

- `tests/Feature/Integration/IntegratedWalkthroughTest.php` (2) — the full-chain walk (53 assertions across both tests): every invariant listed in `validation.md` §2.
- `tests/Feature/Integrity/ForeignKeyActionMatrixTest.php` (8) — raw-delete matrix.
- `tests/Feature/Integrity/AnchorCoverageTest.php` (3) — PRAGMA-driven anchor + composite coverage.
- `tests/Feature/Integrity/PartialUniqueIntegrityTest.php` (6) — the 8 partial uniques + 4 duplicate-insert refusals.
- `tests/Feature/Integrity/OrphanCheckTest.php` (2) — every declared FK edge + the workspace-drift check.
- `tests/Feature/Integrity/IndexSanityTest.php` (6) — EXPLAIN QUERY PLAN on the hot paths.

Test-first discipline for a validation phase: the suites were written and run BEFORE the correction commit — they were RED exactly where the schema was (the anchor gaps), the migration closed them, and the full suite went green. No pre-existing test was weakened; the two kit-count/wave tests (`EmailTemplateTest` 18→24 with the R8 templates, `ProfileRebuildMigrationTest` 51→58 waves) were updated by their documented arithmetic as the phases extended them.

## 4. Quality gates (the full set — actual results)

| Gate | Result |
|---|---|
| Pest (complete) | **1289 passed (5323 assertions), 0 failures** |
| Pint | PASS (790 files) |
| PHPStan | 0 errors |
| vue-tsc | clean |
| Vitest | 252 passed (53 files) |
| Production build | OK (known chunk-size warning) |
| migrate:fresh --seed | OK, zero warnings |

## 5. Deviation register (R9; carried registers closed where possible)

- **R9-D1 — single-column FK edges to anchored parents** (registration_history → registrations; matches → client_profiles/rental_applications/listings/match_runs; client_inquiries → client_profiles/listings; rental_applications → listings; viewings → listings; lease_documents → leases; lease_parties → leases; lease_signatures → lease_documents; management_fees/owner_payouts mutual rows; viewing_feedback_reasons → viewing_feedback; the preferred_* children). The writers are lifecycle-exclusive and stamp workspace_id consistently (the R9 sweeps prove it on seeded rows); composite conversion requires SQLite table rebuilds — carried to the later-hardening workstream with the UD-01 landing.
- **R9-D2 — pure-cascade children without workspace_id** (`client_preferred_islands/local_areas/property_types`, `viewing_feedback_reasons`): their isolation rides the parent chain (preference → profile → workspace); the anchor doctrine does not apply to rows that are not workspace-scoped. Documented, deliberate.
- **R9-D3 — the PostgreSQL re-run is environmental.** The dual-engine statements ship identical text with driver guards, but this sandbox has no live PG 17 server; the green claim covers SQLite execution + the pg DDL review. A PG 17 `migrate:fresh` + the sweep re-run is the first hardening-phase task.
- **Carried and closed:** every R2–R8 register is closed against the implemented reality in the traceability matrix; **UD-01 (branch-level authorization) remains the ONE open gate** — its composite-FK and `branch_id` groundwork is in place everywhere (R2-D1 lineage through R7-D9).

## 6. Recovery artifacts (the delivery)

Delivered next to the branch (see `download/phase-08-09-final/README.md` for the exact paths):

- **R8/R9 patches**: the commit-level `format-patch` set (R8: red checkpoint → implementation → docs; R9: validation → docs), the merged `R8-on-top-of-R7.patch` and `R8R9-complete-on-top-of-R7.patch` — both `apply --check`-verified on the R7-tip worktree, and the `git am` replay verified tree-identical to the branch.
- **The full per-phase recovery set** (Phase-01 → R9): `PHASE-01.patch` … `PHASE-R9.patch` (one merged diff per phase increment) + one git bundle per phase — the whole chain verified restorable IN SEQUENCE onto `origin/dev` (`c16b7ac`), with the final tree byte-identical to the branch tip.

Nothing has been pushed.

## 7. Remaining work (honest)

- The dashboard phase (FR-40/AR-30 reports, all staff/owner/client UI surfaces) — every backend contract exists.
- UD-01 branch-level authorization landing.
- The deferred schedulers: the `expire()` runner (R6 register) and lease-end deposit settlement (R7 register).
- The PG 17 sweep re-run (R9-D3) and the R9-D1 composite-FK conversions.
- The SMS provider decision (UD-11, planning) — `DeliveryLogger` + the `SmsGateway` contract are ready.
