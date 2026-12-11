# PHASE-LOG — Phase 01: Organizational Foundation and Geography (HOUSING_4_RAAJJE)

Branch: `phase01-geography` · Base: `c16b7ac` (`origin/dev` tip) · Test-first: `fc20cea` · Final: `94857e9` · Log commit: (this file's commit)

## 1. Objectives

Complete the first dependency layer of the HOUSING_4_RAAJJE Master Database
Schema Blueprint: normalized geographical locations (§3.1–3.4), branch
location coverage (§2.5) and workspace-safe relationships/constraints
(§1.2), reusing the existing branch integration and staff assignments
(§2.1–2.2, implemented in Phase 1 and adopted on `origin/dev`). Backend/DB
layer for later property registration and client location preferences.

## 2. Starting state and Git reconciliation (owner request)

- **Remote had moved**: `origin/dev` @ `c16b7ac` ("Merge branch
  'recovery/phase-2' into dev") — the remote line had absorbed the recovered
  Phase 1 (`4bc34a9`) and Phase 2 (`b8a74b2`) implementations (verified:
  `git diff 6322685 4bc34a9` / `git diff 675d58f b8a74b2` differ only in the
  owner's own docs + .obsidian vault noise, no code) plus restructured docs
  (`docs/phases/`, `docs/role_requirements/`) and a docs-corrections merge.
- The older local snapshot line (`dev` @ `675d58f`: 6322685→721b818→675d58f)
  is preserved untouched on the local branches `dev` and `phase2-recovered`;
  per the owner's instruction ("don't apply changes to older snapshots") it
  was **not** merged or used.
- Phase branch `phase01-geography` created from `origin/dev` @ `c16b7ac`.
- Repository unshallowed (`git fetch --unshallow`) so bundles carry full
  history. Nothing pushed; `main` untouched; no rebase/force/reset.
- Working environment: fresh sandbox without PHP and without root access —
  installed static PHP 8.5.8 (dl.static-php.dev, bulk build with imagick +
  intl) to `/home/z/php85`, composer 2.11.4 via composer.phar. Vendor was
  already present (`composer.json` requires `php ^8.5`, Laravel 13.12.0).

## 3. Previous-phase inspection findings (RULE 1)

- Phase 1 (branches, `branch_user`, `BranchController`, `BranchSeeder`,
  `module:branch` gating, i18n en/no, activity log) and Phase 2 (roles,
  permissions, owner/client profiles, mandatory MFA) are fully implemented
  and covered by passing tests on the base commit.
- Existing `branches` schema deviates from the blueprint deliberately (lean
  schema: no `code/phone/email`; extra `manager_id`) — documented in
  `docs/phases/phase_1/branches.md` and adopted by the owner; **reused
  unchanged**.
- Existing `branch_user` pivot (composite PK `(branch_id, user_id)` +
  timestamps) already guarantees "one active assignment per (branch, user)";
  blueprint's `is_primary/assigned_at/ended_at` have no consumer — reused
  unchanged, deviation registered.
- `owner_profiles.island` and `client_profiles.preferred_islands` are free
  text (no FK) — confirming this phase's geography layer is the missing
  prerequisite; normalizing profiles is a later-phase decision (out of scope
  here).
- Starter-kit conventions confirmed from source: `BelongsToWorkspace` global
  scope + auto-stamp, `ResolveWorkspace` middleware, `canManageBranches`,
  `assertBelongs` 404 pattern, per-controller `currentTenant`, factories in
  flat `Database\Factories\` with explicit `$model`, Pest helpers
  (`createWorkspace/joinWorkspace/workspaceUrl/makeSuperAdmin`), ArchTest
  rules, sqlite `:memory:` tests with FK constraints ON.

## 4. Architecture reused (no duplication)

`BelongsToWorkspace` tenancy, `ResolveWorkspace`, `canManageBranches`
permission gate, `module:branch` route gating (no new module row — coverage
is configuration OF a branch), Spatie activity log (`LogsActivity`),
factories, seeders wired into `DatabaseSeeder`, lang en/no, Pest/TestCase
conventions. No new packages. No frontend changes.

## 5. Requirements implemented

1. **Branch integration** — reused (verified by existing suite, no changes).
2. **Branch staff assignments** — reused (verified by existing suite).
3. **Normalized geographical locations** — new `Geography` domain:
   `countries`, `atolls`, `islands`, `local_areas` + models + factories.
4. **Branch location coverage** — `branch_service_areas` +
   `BranchServiceArea` + `BranchServiceAreaController` + routes + lang.
5. **Workspace-safe relationships and constraints** — `unique(workspace_id,
   id)` anchor on branches; composite FK `(workspace_id, branch_id) →
   branches(workspace_id, id)`; FK indexes per kit convention.

## 6. Database and migration changes

| Migration | Content |
| --- | --- |
| `2026_06_05_100000_add_workspace_id_id_anchor_to_branches_table` | `unique(workspace_id, id)` anchor on `branches` (blueprint §1.2) |
| `2026_06_05_100100_create_countries_table` | `char(2) iso_code` unique, `char(3) iso3_code` NULL, `name` — global |
| `2026_06_05_100200_create_atolls_table` | `name`, `name_dv` NULL, `code` NULL — global, no FKs |
| `2026_06_05_100300_create_islands_table` | FK `atoll_id` cascade, `unique(atoll_id, name)`, `index(atoll_id, is_active)`, `is_active` — global |
| `2026_06_05_100400_create_local_areas_table` | FK `island_id` cascade, `unique(island_id, name)` — global |
| `2026_06_05_100500_create_branch_service_areas_table` | FK `workspace_id` + FK `island_id` (both cascade), composite FK `(workspace_id, branch_id) → branches(workspace_id, id)` cascade, `unique(workspace_id, branch_id, island_id)`, `index(island_id)` |

Verified: `migrate:fresh --seed` on the dev sqlite ran all migrations + all
seeders; row counts `countries=60, atolls=19, islands=3, local_areas=6,
branch_service_areas=3`; Kaafu islands `[Hulhumalé, Malé, Villingili]`;
coverage `[male→Malé, hulhumale→Hulhumalé, villingili→Villingili]`; anchor
index present. All six migrations `[1] Ran` in `migrate:status`.

## 7. Backend changes

| File | Change |
| --- | --- |
| `app/Domains/Geography/Models/{Country,Atoll,Island,LocalArea}.php` | new — global reference models, central connection, relations + `active` scopes |
| `app/Domains/Branches/Models/BranchServiceArea.php` | new — workspace-owned coverage model, `BelongsToWorkspace`, activity log `branch_service_area` |
| `app/Domains/Branches/Http/Controllers/BranchServiceAreaController.php` | new — JSON index, attach/detach with validation (exists + active + per-branch uniqueness) |
| `database/factories/{Country,Atoll,Island,LocalArea,BranchServiceArea}Factory.php` | new |
| `database/seeders/GeographySeeder.php` | new — 60 curated countries, 19 atolls, 3 islands, 6 sub-areas; idempotent |
| `database/seeders/BranchServiceAreaSeeder.php` | new — branch↔island coverage by slug/name; tolerant + idempotent |
| `database/seeders/DatabaseSeeder.php` | modified — geography + coverage in dependency order |
| `routes/workspace.php` | modified — 3 routes in the `module:branch` group |
| `lang/en/branch.php`, `lang/no/branch.php` | modified — coverage flash keys |

## 8. Authorization and tenancy

- View (JSON index): any workspace member (`ResolveWorkspace` 403s
  non-members) — tested.
- Attach/detach: `manage branches` via `Workspace::canManageBranches`
  (Admin + Editor; super-admin `Gate::before` bypass) — tested (403 for
  plain member, pass for Admin).
- Cross-workspace: branch from another workspace → 404 (`assertBelongs`) —
  tested; **plus DB-level enforcement** via the composite FK — tested with a
  raw insert (workspace A, branch of workspace B → `QueryException`).
- Geography tables carry no `workspace_id` (global reference data) —
  blueprint §3 defines no workspace column; tenancy lives on coverage rows.

## 9. Frontend changes

**None — intentional.** The phase deliverables list contains no UI; coverage
is a backend/data layer for later phases. The JSON index endpoint is
ready for a future branch-show integration; no `BroadcastsResourceChanges`
(no live UI surface yet). Starter-kit UI untouched.

## 10. Tests created (test-first, all NEW files)

| File | Coverage |
| --- | --- |
| `tests/Feature/Geography/GeographyReferenceTest.php` | hierarchy relations; `unique(atoll_id,name)`; same-name-different-atoll allowed; `unique(island_id,name)`; `iso_code` uniqueness; NOT NULL atoll FK (raw insert); `active` scopes |
| `tests/Feature/Geography/GeographySeederTest.php` | Maldives + curated countries (≥40, alpha-3 present); exactly 19 atolls with canonical codes; Kaafu islands; Malé/Hulhumalé sub-areas; `name_dv` left NULL (no invention); idempotency |
| `tests/Feature/Branch/BranchServiceAreaTest.php` | auth redirect; 403 plain member; 403 non-member; JSON index shape; attach; unknown island; inactive island rejected; duplicate coverage rejected; same island for another branch allowed; cross-workspace 404 (member + super-admin); **composite-FK workspace safety (raw insert)**; detach; 404 detach; branch/island cascade; activity log entry |
| `tests/Feature/Branch/BranchServiceAreaSeederTest.php` | coverage mapping for 3 branches; idempotency; skip without workspace; skip without island |

No existing test file was modified, weakened or deleted.

## 11. Test-first results BEFORE implementation (commit `fc20cea` only)

`php artisan test tests/Feature/Geography tests/Feature/Branch/BranchServiceAreaTest.php tests/Feature/Branch/BranchServiceAreaSeederTest.php`
→ **31 failed, 1 passed (1 assertion), duration 2.34s.** Failure taxonomy
(observed): 19× `Class "App\Domains\Geography\Models\Atoll" not found`;
10× `BindingResolutionException: Target class [Database\Seeders\GeographySeeder] does not exist`;
remainder `Error` (missing `BranchServiceArea` / missing routes). All
expected missing-functionality failures; no environment errors.

## 12. Test results AFTER implementation

- New phase tests: **32 passed (80 assertions), 2.9s** (re-verified after the
  factory PHPStan fix).
- Full suite: **773 passed (3026 assertions), 106.8s** — baseline was
  **741 passed (2946 assertions)** on `c16b7ac`; delta = +32, zero regressions.

## 13. Quality-check results

| Check | Baseline (c16b7ac) | After phase |
| --- | --- | --- |
| Pest full suite | 741 passed / 2946 assertions | **773 passed / 3026 assertions** |
| Pint (`vendor/bin/pint --test`, Laravel preset) | 417 files PASS | **440 files PASS** |
| PHPStan (`vendor/bin/phpstan analyse`) | 0 errors | **0 errors** (one factory fix applied: attributes check instead of `=== null` against an `int`-cast attribute) |
| `npm run typecheck` (vue-tsc) | clean | **clean** |
| Vitest (`npm test`) | 53 files / 252 tests | **53 files / 252 tests** |
| `npm run build` | n/a | **built** (pre-existing chunk-size advisory only) |
| `migrate:fresh --seed` (dev sqlite) | n/a | **all migrations + seeders ran**; seeded counts verified via tinker |

## 14. Git commits created

| Commit | Content |
| --- | --- |
| `c16b7ac` | base (= `origin/dev`, not created by this phase) |
| `fc20cea` | "Phase 01 — test-first checkpoint: geography reference, coverage endpoints, seeder tests (red)" — test files ONLY (amended once before implementation to fix a self-defeating seeder skip test; re-run red after the amendment: 4/4 seeder tests failed) |
| `94857e9` | "Phase 01 — Organizational Foundation and Geography: geography reference layer, branch location coverage, workspace-safe anchors" — production code + factories + seeders + routes + lang + docs |
| (log commit) | this PHASE-LOG — committed separately so the hashes above are real |

Working tree clean; nothing pushed; `main` untouched.

## 15. Known limitations and unresolved decisions

- **Blueprint deltas registered** (see `docs/phases/phase_01_geography/geography.md`
  deviation register): branches `code/phone/email`; `branch_user`
  `is_primary/assigned_at/ended_at`; `branch_operating_hours` (§2.4, not in
  the five phase requirements); Dhivehi `name_dv`/`island_code` NULL; curated
  country set. Owner decisions needed before later phases.
- **Phase 2 profiles** are user-level 1:1 (`owner_profiles`/`client_profiles`
  without `workspace_id`, globally-unique `id_number`) — differs from the
  blueprint/AD-03 workspace-scoped design; out of scope this phase, flagged
  for the owner.
- No CRUD UI for geography (reference data via seeders); no frontend surface
  for coverage yet.
- Coverage endpoints intentionally do not broadcast (no live UI consumer).
- Environment: static PHP 8.5.8 binary at `/home/z/php85` (sandbox has no
  PHP/system PHP 8.5 and no root); `php.ini` via `PHPRC` raises memory limit
  for the test runner.

## 16. Requirements intentionally excluded

- Owner/Client profile changes (explicit scope restriction).
- Property registration/property tables (explicit scope restriction).
- Auth, users, workspace membership, Spatie roles redesign (explicit
  restriction) — none touched.
- Branch/staff-assignment infrastructure duplication (explicit restriction) —
  existing implementation reused, not modified.
- No GitHub push; no merge into `main`.

## 17. Final completion assessment

**COMPLETE** — all five phase requirements implemented (two reused with
evidence, three built test-first), 32 new tests green, full suite 773 green
(zero regressions), all quality gates green, migrations + seeders verified
end-to-end, docs updated (`docs/phases/phase_01_geography/geography.md`,
`docs/first_init_docs/architecture/database-schema.md`), recovery artifacts
produced and verified. Deviations are documented and require owner decisions
before later phases; none block this phase's completeness.
