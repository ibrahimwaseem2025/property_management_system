# Remediation test coverage — where the recommended anchor regression tests live (H0.3)

**Date:** 2026-12-19
**Purpose:** map the regression tests recommended by the
`docker-restart-loop-migration-fix` plan (§I "Testing strategy") onto the
tests that already provide equivalent coverage, and name the two gaps the W1
phase closes — so nobody duplicates existing suites.

The existing integrity suites (all shipped, all PRAGMA/catalog-driven, all
running on every CI pass):

| Suite | What it proves |
|---|---|
| `tests/Feature/Integrity/AnchorCoverageTest.php` | (1) every workspace-scoped business table carries `UNIQUE(workspace_id, id)`; (2) every cross-entity FK to an anchored parent is composite, with the R9-D1 exception list; (3) the `client_preferences` anchor migration (`…000150`) sorts **before** `create_match_runs` and `create_property_matches`; (4) branch references on branch-scoped records ride composite `(workspace_id, branch_id)` FKs |
| `tests/Feature/Integrity/ForeignKeyActionMatrixTest.php` | delete actions on the money/lifecycle edges: RESTRICT under leases/payments/deposits, workspace-delete cascade anchor, SET NULL actor paths |
| `tests/Feature/Integrity/OrphanCheckTest.php` | no orphaned rows across every declared FK edge in the seeded dataset; composite children stay anchored to the parent workspace on real rows |
| `tests/Feature/Integrity/PartialUniqueIntegrityTest.php` | each partial unique exists **with its WHERE clause** in the live schema + engine-level duplicate rejection (BR-54 lease, payment external ref, rent schedule, payout) |
| `tests/Feature/Integrity/IndexSanityTest.php` | hot reads are index-served, not scanned |

## Recommendation → coverage map

| # (plan §I) | Recommended check | Where it is covered | New test needed? |
|---|---|---|---|
| 1 | Fresh migration completes; anchor exists | `AnchorCoverageTest` ordering test + anchor test; every suite run migrates fresh | **No** — equivalent coverage exists |
| 2 | Existing-DB migration is idempotent (no duplicate-index error) | `hasIndex()` guards in `…000150` and `…100100` (both up() paths return early when the anchor exists); exercised by the rollback-wave test (`ProfileRebuildMigrationTest`) | **No** — guard is structural and exercised |
| 3 | Composite FK rejects a cross-workspace reference at the engine level | Anchor/FK **shape** is asserted statically, but engine-level *rejection* of a mismatched `(workspace_id, id)` insert is not yet tested | **Yes — W1/H1.4** adds the PG catalog rejection test (driver-scoped; no duplication of the shape assertions) |
| 4 | Preference deletion behaviour while referenced | Analogous RESTRICT coverage exists for match runs (`MatchRunTest`); the **preference** edge is not suite-covered. Semantics correction: the plan expected `restrictOnDelete()` to be adopted; the shipped code kept `ON DELETE SET NULL`, and because the children's `workspace_id` is NOT NULL the engine refuses the delete anyway (live-verified 2026-12-19 — see `DECISIONS.md` D-8: *delete-blocked-while-referenced*) | **Yes — W1/H1.4** adds the engine-level preference-delete test asserting the verified D-8 behaviour (no migration is made) |
| 5 | Workspace cascade delete through tenant rows | `ForeignKeyActionMatrixTest` "cascades a workspace delete through its tenant rows (the nuclear anchor)" | **No** — equivalent coverage exists |
| 6 | Docker startup stays healthy (no restart loop) | Root cause is the migration ordering (covered by the `AnchorCoverageTest` ordering test). Container/supervisord behaviour is owner-environment; `/up` DB+Redis probe is covered by `HealthEndpointsTest` | **No** — engine-level root cause is suite-covered; container supervision is out of Pest scope |
| 7 | Entrypoint exits non-zero on migration failure | Same reasoning as 6 (`set -e` in `docker/entrypoint.sh`) | **No** — infra behaviour, documented in the relocated plan |
| 8 | `/up` health endpoint | `HealthEndpointsTest` | **No** — existing coverage |
| 9 | No repeated migration execution after restart | Laravel records applied migrations in `migrations`; the entrypoint runs `migrate --force` (idempotent by design) | **No** — framework guarantee; no suite test required |

## Outcome

- **No new test duplicates existing coverage.** The two genuine gaps (3 and 4)
  are closed by the W1/H1.4 PostgreSQL catalog tests, which extend the
  integrity suite rather than restate it.
- The anchor-regression recommendations are **covered by
  `AnchorCoverageTest`** as follows: the 42830 ordering defect by the ordering
  test (test 3 above), the anchor presence by the anchor test, and the
  composite-FK shape by the exception-listed FK test.
