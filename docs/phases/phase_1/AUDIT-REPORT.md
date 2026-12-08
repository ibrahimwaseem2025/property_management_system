# Phase 1 Implementation Recovery and Audit — HOUSING_4_RAAJJE

Audit date: 2026-12-07 · Auditor: developer-assistant · Mode: read-only (no source files modified, no commits created)

## 1. Git and commit information

| Item                             | Value                                                                                                                   |
| -------------------------------- | ----------------------------------------------------------------------------------------------------------------------- |
| Current branch (cloud workspace) | `dev` (local-only, no upstream configured)                                                                              |
| Current commit                   | `6322685d16ff916d56f0c6617f515a4634f75b45`                                                                              |
| Subject                          | "Branch module — Phase 1 organisational foundation"                                                                     |
| Timestamp                        | 2026-12-06 22:15:20 +0000                                                                                               |
| Commits created during Phase 1   | Exactly one (`6322685`); base is `5de2d37`                                                                              |
| Pushed to remote?                | **NO.** `origin/dev` exists on GitHub but sits at `5de2d37` (the base). Local `dev` is one commit ahead.                |
| Remote URL                       | `https://github.com/ibrahimwaseem2025/property_management_system.git`                                                   |
| Uncommitted changes              | None — `git status --porcelain` is empty                                                                                |
| Where the work lives             | Only in this cloud workspace (as commit `6322685` on local `dev`) + the recovery artifacts exported next to this report |

## 2. Files changed — complete inventory (24 files, +2,250 / −0)

No files were deleted. No events/listeners/observers/jobs were created or modified (broadcasting uses the existing `BroadcastsResourceChanges` trait from controllers, per kit convention).

### Added (14)

| File | Purpose |
| --- | --- |
| `database/migrations/2026_06_02_100000_create_branches_table.php` | `branches` table: workspace FK (cascade), name, slug, address (nullable), `is_active` (default true), `manager_id` FK→users (SET NULL); `unique(workspace_id, slug)`, `unique(workspace_id, name)`, `index(workspace_id, is_active)`, `index(manager_id)` |
| `database/migrations/2026_06_02_100100_create_branch_user_table.php` | `branch_user` pivot: composite PK `(branch_id, user_id)`, both FKs cascade, timestamps, reverse index on `user_id` |
| `app/Domains/Branches/Models/Branch.php` | Model: `BelongsToWorkspace` (row-level tenancy), `LogsActivity` (log name `branch`), `workspace()`, `users()` (pivot with timestamps), `manager()`, `scopeActive` |
| `app/Domains/Branches/Http/Controllers/BranchController.php` | 11 actions: index, store, show, update, archive, activate, destroy, liveRow, assignStaff, removeStaff, setManager; tenant guards + broadcasts on every mutation |
| `config/branch.php` | Default module enabled-flag (`BRANCH_ENABLED`), read only until the `modules` table row exists |
| `database/factories/BranchFactory.php` | Factory with `archived()` state; slug generated like the controller does |
| `database/seeders/BranchSeeder.php` | Malé / Hulhumalé / Villingili into the default workspace; `firstOrCreate` on `(workspace_id, slug)` → idempotent |
| `docs/branches.md` | Job story, preflight decision table, schema, FK behaviour, route table, seeding notes |
| `lang/en/branch.php`, `lang/no/branch.php` | Backend flash-message strings (en + no) |
| `resources/js/Pages/Branches/Index.vue` | List page: datatable, stats strip, search/status filters, create dialog, archive/delete confirms, surgical live-row updates |
| `resources/js/Pages/Branches/Show.vue` | Detail page: details tab + Log tab (composable-gated), edit dialog, staff assign/remove, manager set/clear |
| `tests/Feature/Branch/BranchControllerTest.php` | 19 Pest tests (see §6) |
| `tests/Feature/Branch/BranchSeederTest.php` | 3 Pest tests (see §6) |

### Modified (10) — all additive, no existing behaviour changed

| File | Change |
| --- | --- |
| `app/Domains/Workspaces/Models/Workspace.php` | +21 lines: `canManageBranches()` mirroring `canManageEquipment()` (super-admin / `manage all files` / membership + `manage branches` permission) |
| `app/Domains/Modules/Services/ModuleRegistry.php` | +1 line: `'branch' => config('branch.enabled')` default |
| `app/Providers/AppServiceProvider.php` | +5 lines: morph alias `'branch' => Branch::class` (activity-log subjects + admin module counts) |
| `routes/workspace.php` | +24 lines: 11 routes under `->middleware('module:branch')`, all `whereNumber`-constrained, names `workspace.branches.*` |
| `database/seeders/ModuleSeeder.php` | +10 lines: module registry row `branch` (morph alias, capabilities `files:false, log:true`) |
| `database/seeders/RoleAndPermissionSeeder.php` | +8 lines: `manage branches` permission + grant to Admin and Editor roles |
| `database/seeders/DatabaseSeeder.php` | +3 lines: `BranchSeeder` wired after `ModuleSeeder` |
| `resources/js/composables/useSidebarItems.ts` | +6 lines: sidebar entry, hidden when module disabled |
| `resources/js/i18n/en.ts`, `resources/js/i18n/no.ts` | +55 lines each: `rail.branches` + full `branch.*` UI strings |

## 3. Database implementation (verified by fresh migration + schema dump, not by assumption)

Executed `migrate:fresh` on a scratch SQLite; every migration ran; dumped via `PRAGMA`:

**`branches`**: `id` PK · `workspace_id` NOT NULL FK→`workspaces` **CASCADE** · `name` varchar NOT NULL · `slug` varchar NOT NULL · `address` NULL · `is_active` NOT NULL default 1 · `manager_id` NULL FK→`users` **SET NULL** · timestamps.
Indexes: `branches_workspace_id_is_active_index`, `UNIQUE branches_workspace_id_name_unique`, `UNIQUE branches_workspace_id_slug_unique`, `branches_manager_id_index`.

**`branch_user`**: composite PK `(branch_id, user_id)` · timestamps · FK `branch_id`→`branches` **CASCADE** · FK `user_id`→`users` **CASCADE** · index `user_id`.

- **Workspace↔Branch**: one-to-many; row-level tenancy via FK + `BelongsToWorkspace` global scope (auto-filters all queries, auto-stamps `workspace_id` on create). No branch can be global.
- **Branch↔User**: many-to-many → **a user can be assigned to several branches** of the same workspace. (Supported by schema; note §9: no explicit multi-branch test.)
- **Managers**: single nullable `branches.manager_id` → `users`. Invariant (controller-enforced): manager must be assigned staff; assigning a non-staff manager auto-attaches them; clearing nulls the column but keeps them as staff; removing the manager-as-staff is refused until reassigned.
- **Deletion/archival**: archive = `is_active=false` (stays listed, filterable); delete = hard delete, pivot cascades; no `SoftDeletes` (documented decision).
- **Workspace isolation**: global scope + middleware (see §4).

## 4. Authorization and tenancy

- **Permission introduced**: `manage branches` (workspace-scoped, Spatie teams).
- **Roles receiving it**: workspace **Admin** and **Editor** (`RoleAndPermissionSeeder`).
- **Backend enforcement (not UI-only)**:
  1. `ResolveWorkspace` middleware → non-members get **403** before any branch code runs; workspace becomes the active tenant (sets Spatie team id + activates the `BelongsToWorkspace` scope).
  2. `{branch}` route-model binding resolves **under the active tenant** → a branch id from another workspace **404s** (global scope). Verified by test.
  3. Controller `assertBelongs()` is a redundant second guard → 404.
  4. Every manage action calls `abort_unless($workspace->canManageBranches(...), 403)`.
  5. Staff/manager targets must exist in `workspace_user` for **this** workspace (validation `Rule::exists('workspace_user', ...)`) → cannot attach a foreign user to a branch.
- **Admins' global access**: `is_super_admin` column + `Gate::before` in `AppServiceProvider` returns `true` for super-admins on every ability check; `ResolveWorkspace` also lets them enter any workspace without membership. Verified by test.
- **Enforcement location**: backend (middleware + controller + validation + DB constraints). Frontend only hides actions via the `can_manage` prop.

### Security / tenancy gaps (honest)

1. **"Branch managers restricted to their branches" is NOT implemented** — a branch manager is *data* (`manager_id`), not an authorization concept. Any workspace Admin/Editor manages *any* branch; any member views *any* branch of their workspace. Per-branch ACLs (e.g., manager can edit only their branch) do not exist. `docs/branches.md` documents this as a deliberate Phase-1 scope ("still only data at this phase"), but if your assignment requires it, it must be designed (e.g. `is_manager` on the pivot + policies) before Phase 2.
2. Slug-uniqueness race: the `uniqueSlug()` loop is friendly-path only; a true race hits the DB unique index → 500 (QueryException), not a validation error. Acceptable; worth a catch-and-report later.
3. No dedicated Policy class for Branch (kit convention here is controller-level checks, consistent with Equipment).

## 5. Workflow → file map

| Workflow | Backend | Frontend |
| --- | --- | --- |
| Listing (search/status filter, stats, sort) | `BranchController::index` + `baseQuery`, `workspaceStats`, `row` | `Index.vue` (CmdDataTable, live-list composable) |
| Creating (name/address; auto unique slug; broadcast) | `BranchController::store` + `validateBranch` + `uniqueSlug` | `Index.vue` create dialog (`useForm`) |
| Updating (slug immutable; `is_active` only when payload carries it) | `BranchController::update` | `Show.vue` edit dialog |
| Archiving / activating | `BranchController::archive` / `::activate` | `Index.vue` row actions + `Show.vue` |
| Deleting (warn; pivot cascades) | `BranchController::destroy` | `Index.vue` confirm dialog |
| Assigning staff (member-only, no duplicates) | `BranchController::assignStaff` | `Show.vue` staff picker |
| Removing staff (manager protected) | `BranchController::removeStaff` | `Show.vue` staff table |
| Assigning manager (auto-attach; clear keeps staff) | `BranchController::setManager` | `Show.vue` manager select |
| Live row after any mutation | `BranchController::liveRow` | `Index.vue` `useLiveList` |

## 6. Tests and validation — executed vs merely created

### Created (this audit ran them all — results below)

`tests/Feature/Branch/BranchControllerTest.php` (19 tests):
1. requires authentication → redirect to login
2. lists branches with stats (Inertia props asserted)
3. creates with auto workspace-unique slug ("Malé Branch" → `male-branch`)
4. rejects duplicate name in workspace; same name OK in **another** workspace
5. uniquifies slug collisions (`male-branch`, `male-branch-2`)
6. updates but keeps slug immutable
7. archives and re-activates
8. deletes and cascades pivot
9. Editor can manage branches
10. plain member: view OK, writes 403 (create/update/archive)
11. non-members 403; cross-workspace branch id → 404 on GET/PUT (row-level isolation)
12. platform super-admin: full access without membership
13. staff assign/remove; duplicate rejected; non-member of workspace rejected
14. manager set (auto-attach) and cleared (stays staff)
15. refuses to remove staff who is manager
16. rejects manager who is not a workspace member
17. live-row shape
18. module disabled → 404
19. activity entry recorded under `branch` log

`tests/Feature/Branch/BranchSeederTest.php` (3 tests): seeds exactly the 3 branches into the default workspace with correct slugs; idempotent on re-run; skips quietly when default workspace missing.

### Executed in this audit (observed output)

| Check | Command | Result |
| --- | --- | --- |
| Phase 1 tests | `vendor/bin/pest tests/Feature/Branch` | **22 passed, 101 assertions, 2.01s** |
| Full regression suite (sequential) | `php -d memory_limit=2G vendor/bin/pest` | **657 passed, 17 failed** (all 17 = `Imagick`/`ffmpeg` missing extensions) |
| Pre-existing proof | Same 17 tests run on `main` (`5de2d37`) | **identical 17 failures** → 0 regressions from Phase 1 |
| Migration test | `migrate:fresh` on scratch DB + `PRAGMA` dump | All migrations ran; schema matches design exactly (no dedicated migration test file exists in the kit) |
| Vitest | `npx vitest run` | **252/252 passed (53 files)** |
| vue-tsc (`npm run typecheck`) | `npx vue-tsc --noEmit` | **clean (exit 0)** |
| Pint (`make test-all` step 1) | `vendor/bin/pint --test` | **PASS, 399 files** |
| Larastan full project (step 2) | `vendor/bin/phpstan analyse --memory-limit=1G` | **OK, no errors** |
| `php artisan test --parallel` (step 3) | — | **NOT runnable in this sandbox** (static PHP binary breaks paratest wrapper). Sequential full suite above is the equivalent coverage. |
| Workspace isolation tests | subset of run 11 | executed, passed |
| Branch authorization tests | subset of run 10 | executed, passed |

Not executed: `make test-all` as a whole (needs Docker + the kit's container; run it on Fedora), media/avatar E2E paths (blocked by missing PHP extensions in this sandbox).

## 7. Architecture review vs starter-kit conventions

- **User/Workspace architecture**: untouched. Branch hooks into `ResolveWorkspace` tenancy without modifying it.
- **BelongsToWorkspace**: reused, not modified. No hand-written `where('workspace_id')` in hot paths except the index base query (which is the trait's documented pattern for the root query builder — `EquipmentController` does the same).
- **Spatie teams**: `manage branches` follows the exact seeding pattern of `manage equipment`; `checkScopedPermission` reused via `canManageBranches`.
- **Module registry / sidebar**: `module:branch` middleware + `modules` row + `useSidebarItems` `hideWhen` — identical to Equipment/EquipmentCategory.
- **ResourceChanged broadcasts**: controller-call via the existing trait, no observers, no new events/listeners. Tested only indirectly (no explicit broadcast assertion — see §9).
- **Frontend/validation patterns**: Command components, PrimeVue confirm, `useForm` + Inertia errors, i18n in both locales — consistent with existing pages.
- **Files/activity-log**: lean module shape (`files:false, log:true`), morph alias `branch` for activity subjects — same as `equipment_category`.
- **Duplication check**: no existing file's behaviour changed; all 10 modifications are additive registrations. No duplicated tenancy/permission logic (it calls shared helpers).

## 8. Recovery instructions (your local Fedora repository)

The commit is **not pushed** — pushing from this sandbox requires your GitHub credentials, which are not configured here. Two recovery artifacts are provided in `download/phase1-recovery/` (created with `git format-patch` / `git bundle`, verified to apply on base `5de2d37`):

1. `0001-Branch-module-Phase-1-organisational-foundation.patch` (116 KB, full commit with message + authorship)
2. `dev-phase1.bundle` (32 KB git bundle; requires base `5de2d37`, which your `origin/dev` satisfies)

**Recommended (patch, preserves the commit):**
```bash
cd ~/path/to/property_management_system
git fetch origin && git checkout dev && git reset --hard origin/dev   # ensure clean base
git am --3way /path/to/0001-Branch-module-Phase-1-organisational-foundation.patch
git log --oneline -2        # inspect — you should see 6322685 on top
git show --stat HEAD        # review all 24 files
```

**Alternative (bundle):**
```bash
git bundle list-heads /path/to/dev-phase1.bundle
git fetch /path/to/dev-phase1.bundle $(git bundle list-heads /path/to/dev-phase1.bundle | awk '{print $2}'):recovered-phase1
git diff main..recovered-phase1 --stat
git merge --ff-only recovered-phase1 dev   # or cherry-pick
```

**After applying, on Fedora (with your full PHP stack):**
```bash
vendor/bin/pint --test && vendor/bin/phpstan analyse --memory-limit=1G --no-progress
vendor/bin/pest tests/Feature/Branch       # expect: 22 passed
php artisan migrate && php artisan db:seed # seeds the 3 branches
git push origin dev                        # only after you are satisfied
```
Nothing here resets or overwrites anything: `git am` adds one commit on top; your local history is untouched otherwise.

## 9. Final assessment

**Genuinely complete** (verified, not assumed): schema + migrations (dump-verified); model + tenancy; controller CRUD/staff/manager with backend authorization; module registration + permissions + sidebar + i18n; both Inertia pages; seeder; 22 new tests, all passing; full regression suite proven non-regressing; Pint, full-project Larastan, Vitest, vue-tsc all green.

**Partially complete**:
- *Branch-manager authorization*: manager is data only; no branch-scoped permission rules. Documented as deliberate, but it does not fulfil a literal reading of "branch-level access rules / managers restricted to their branches."
- *Multiple branches per user*: supported by the schema but not covered by an explicit test.
- *Broadcast assertions*: `broadcastResourceChanged` is called on every mutation but no test asserts the event payload.

**Missing**: nothing else from the Phase 1 checklist. Note two sandbox-side limitations (not code gaps): `artisan test --parallel` and the 17 Imagick/ffmpeg media tests require a full PHP stack — run `make test-all` on Fedora to close them.

**Potentially incorrect / to watch**: slug race → 500 under a true concurrent duplicate (rare, single-tenant admin UI); `update()` deliberately cannot change `is_active` (dedicated endpoints) — confirm that matches your intent; seeded workspace is named "Laravel Starter Kit" in dev — BranchSeeder targets the *default* workspace by config, so in your real Housing_4_Raajje workspace it will seed correctly.

**Fix before Phase 2** (recommended order):
1. Recover locally + run `make test-all` on real hardware.
2. Decide the manager-authorization question: keep "manager = data" or add `is_manager` pivot flag + policies. Phase 2 entities will hang off this decision.
3. Add the two small tests (multi-branch membership; broadcast assertion).
4. Optionally wrap validation in a FormRequest when Phase 2 adds more rules.

**Recommended next action**: apply the patch on Fedora, verify with `make test-all`, review `docs/branches.md` §Preflight, then answer the manager-authorization question before starting Phase 2.
