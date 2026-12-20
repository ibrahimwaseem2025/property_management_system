# Repository Reconciliation — canonical baseline decision (H0.2 / D-2)

**Date:** 2026-12-19
**Status:** DECIDED (recorded; no history was rewritten)
**Decision:** the `origin/dev` lineage at `a4234f3` is the canonical
development baseline. The local branch `phase08-r8-r9-maintenance-validation`
@ `bf67aeb` is preserved untouched and recommended for archiving behind a tag.
All new work proceeds on feature branches cut from `origin/dev` and lands
through pull requests.

---

## 1. The two baselines (facts, verified 2026-12-19)

| Baseline | Commit | What it is |
|---|---|---|
| `origin/dev` | `a4234f3` "Merge phase schema update and completed feature work" | The upstream line: contains everything `bf67aeb` shipped **plus** the remediation delta (44 files, +6237/−48): the G-0 `AppSetting` cache fix (+ its 8-test suite), the PG anchor migration `2026_06_11_000150`, the idempotent `100100` rework, dual-engine partial unique indexes, `ProfileBackfillValidator` `havingRaw` (42703), Pulse cache configuration, and the docs package (`docs/architecture/*`, `docs/database_schema/*`, `docs/phases/phase_3r45`). |
| local `phase08-r8-r9-maintenance-validation` | `bf67aeb` | The local test-first history: 31 commits (`fc20cea` Phase 01 → `bf67aeb` Phase R9 docs pass) built on merge-base `c16b7ac`. Working tree clean; not pushed. |

`git merge-base bf67aeb a4234f3` = `c16b7ac` — by **commit graph** the two
lines diverged; by **content** `a4234f3` contains all of `bf67aeb`'s work
(squash-merge) plus the remediation.

## 2. Nothing in `bf67aeb` is lost (the carry-forward check)

`git diff a4234f3 bf67aeb --numstat` reduces to 44 files; the files where the
local branch still *adds* lines relative to `origin/dev` are exactly the nine
older variants below — every one is superseded by the remediated version on
`origin/dev`:

| File | `bf67aeb` variant | `a4234f3` supersedes with |
|---|---|---|
| `app/Domains/Settings/Models/AppSetting.php` | caches the attribute array with `rememberForever`, no version stamp | the G-0 fix: `CACHE_VERSION = 2` payload + `isUsableCachePayload()` per-key validation (+95/−82) |
| `app/Domains/Profiles/Services/ProfileBackfillValidator.php` | `->having('c', '>', 1)` (query builder; PG 42703) | `havingRaw` PG-safe form |
| `app/Domains/Property/Http/Controllers/PropertyRegistrationController.php` | lazy `history()` access | eager-loaded history mapping |
| `config/cache.php` | `'serializable_classes' => false` | Redis serializable allowlist |
| `.env.example` | `PULSE_CACHE_DRIVER=database` pinned with the lock-noise comment | `PULSE_CACHE_DRIVER=redis` + serializer guidance |
| `2026_06_08_000700_create_client_preferences_table.php` | partial unique via `DB::statement(... WHERE "is_default" = 1)` (PG 42883 boolean literal) | dual-engine-safe partial unique |
| `2026_06_09_000700_create_property_media_table.php` | same pattern | dual-engine-safe partial unique |
| `2026_06_11_100100_add_workspace_anchor...` | anchor owned here, ordered after dependents | idempotent no-op; anchor ownership moved to `2026_06_11_000150` (ordering fix) |
| `tests/Feature/Profiles/ProfileRebuildMigrationTest.php` | rollback wave 58 | re-expressed wave count for the reworked migration set |

**Verdict:** zero content in `bf67aeb` needs carrying forward. The local
branch's value is its **history** (the test-first commit structure), which is
preserved by leaving the branch untouched.

## 3. Decision and rationale

1. **Canonical:** `origin/dev` @ `a4234f3`. It contains the remediated G-0
   cache, the PG-compatible migration ordering (the Docker restart-loop fix),
   and the docs package; building on anything else would re-import the
   pre-remediation variants.
2. **Preservation:** `bf67aeb` is never reset, rebased, force-pushed or
   deleted. Recommended (owner-run, non-destructive):
   `git tag archive/test-first-r1-r9 bf67aeb`
3. **Workflow (safe feature-branch + PR):**
   - Branch from `origin/dev`: `git checkout -b feature/<task> origin/dev`.
   - Small, single-purpose PRs; PRs target `dev`; no direct pushes to `dev`.
   - `git apply --check` every delivered patch against the recorded base
     commit before applying (each patch file names its base SHA).
   - No `reset`/`rebase`/`force-push` on shared branches — ever.
   - Dependabot PRs rebase normally through the GitHub UI onto the new `dev`
     head; no local history operation is required.
4. **Implementation lineage of this delivery:** the W0–W3 work was produced on
   `feature/w0-w3-implementation`, cut at `a4234f3`; every patch names
   `a4234f3` as its base.

## 4. Open GitHub activity to review (owner action)

The remote had active Dependabot PRs at reconciliation time. Recommended
review order once the W-series patches are applied and pushed: (1) apply and
PR the W-series patches first so `dev` carries the remediation baseline
follow-up, (2) then let Dependabot branches rebase onto the updated `dev` and
merge them through normal CI. No PR should be force-merged or have its base
rewritten.

## 5. History-preservation guarantees honoured

- No branch was deleted, reset, rebased or force-pushed.
- The only local git mutations were: a fetch that advanced
  `refs/remotes/origin/dev` (`c16b7ac` → `a4234f3`), two read-only worktrees,
  and the new `feature/w0-w3-implementation` branch.
