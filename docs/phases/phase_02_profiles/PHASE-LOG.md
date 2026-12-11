# PHASE-LOG — Phase R1: Identity and portal profiles (HOUSING_4_RAAJJE)

Branch: `phase02-r1-identity-profiles` · Base: `phase01-geography` tip `c6fa02d` (= `origin/dev` `c16b7ac` + 3 Phase-01 commits) · Test-first: `ee67594` · Implementation: (commit) · Log: (this file's commit)

## 1. Objective

Implement AD-02/03/05/07 per the approved design set (`download/phase-02-schema/`): the canonical identity registry, workspace-scoped hardened owner/client profiles, structured client preferences — carrying the approved precursor migration set M1–M8 rebased onto Phase 01 geography (districts steps replaced by geography pivots).

## 2. Repository baseline (verified this session)

- `git fetch origin` clean; `origin/dev` unchanged at `c16b7ac`; local `phase01-geography` = origin/dev + 3 phase commits (test checkpoint, implementation, phase log); working tree clean at branch cut.
- **Dependency check:** Phase 01 geography is NOT yet merged into `origin/dev`; R1 therefore cuts from the `phase01-geography` lineage (never from an older snapshot, never rebase/force/reset) so the geography tables the R1 schema pivots against exist. When Phase 01 merges, this branch merges cleanly (same base).
- Phase-01 work preserved untouched; no push; `main` untouched.
- Working environment: sandbox without PHP — restored the static PHP 8.5.8 CLI build **with imagick + intl** (dl.static-php.dev bulk channel) to `/home/z/php85/` (same tooling as Phase 01's log). All test/QA runs use it with `memory_limit` raised.

## 3. Execution preconditions

- **U17 (dev-database assumption): accepted by the owner's explicit instruction to implement R1.** Verified directly: the dev SQLite database holds 0 owner/client profile rows and is fully re-creatable via `migrate:fresh --seed`; the backfills were nonetheless written data-safe (idempotent, quarantine-first) and are proven against genuine legacy-shaped rows by the rollback+replay test suite.
- **U4′/U7′ (preference backfill mapping):** implemented per the approved design — legacy `preferred_islands` free text parsed onto seeded islands by exact name (case-insensitive, trim); unmatched tokens kept in the legacy column and logged; `min/max bedrooms`, `max_rent_budget`, `furnished` → default preference row. No district tables (superseded by geography).

## 4. Test-first evidence

- Checkpoint commit `ee67594` — 109 red failures against the shipped Phase 2 code (`BindingResolutionException: IdentityVault does not exist` + missing tables/columns), exactly the documented expectation.
- Suites (final, all green):
  - `tests/Feature/Profiles/IdentityRegistryTest.php` — 18 (encryption at rest, blind-index uniqueness per (workspace, type), same-document owner+client sharing one row, cross-workspace duplicate allowed, hash/ciphertext never serialized, masked accessor, RESTRICT on referenced registry rows, race retry)
  - `tests/Feature/Profiles/OwnerProfileTest.php` — 36 (workspace scoping incl. multi-workspace AD-03 listing, RESTRICT user FK, soft delete, verify/suspend lifecycle incl. illegal-transition 422, registry write-through BR-16, encrypted bank at rest, `sensitive_access` audit without value/hash leakage, composite-FK raw-insert violations, UNIQUE(workspace_id, user_id))
  - `tests/Feature/Profiles/ClientProfileTest.php` — 23 (same hardening matrix + managed-by AR-33, nationality country link, verify/block lifecycle)
  - `tests/Feature/Profiles/ClientPreferenceTest.php` — 12 (partial-unique default row dual-engine, pivot cascades + composite PKs, BR-15 static test, matchingCriteria surface)
  - `tests/Feature/Profiles/ProfileBackfillTest.php` — 11 (bank encryption idempotency, V2/V3/V6 failures, V4/V5 structural proofs, V1–V6 positive pass, preference backfill + island parse + idempotency, PropertyTypeSeeder)
  - `tests/Feature/Profiles/ProfileRebuildMigrationTest.php` — 3 (rollback-12 + replay over legacy rows: attach/duplicate/quarantine, registry creation per workspace, bank encryption, finalize drops + NOT NULL; V1-abort drops nothing; double-replay no-op)
  - `tests/Feature/Profiles/ProfilesIsolationTest.php` — 6 (two-workspace isolation matrix per the kit pattern)
- Phase 2 tests re-expressed per breaking-change register §14.3 (see D4); `H4rRegistrationTest` updated for the workspace-stamped registration profile.

## 5. Implementation summary

**Migrations (12, ordered `2026_06_08_*`):** property_types → identity_registry → augment_owner_profiles → augment_client_profiles → backfill_profile_workspaces → backfill_identity_registry → finalize_profiles → client_preferences → 3 pivots → backfill_client_preferences. SQLite rebuilds via `RebuildSchema::copySwap` (backup-without-indexes → drop → create → copy-back — releases SQLite's global index names safely); PostgreSQL ALTER paths; reversible `down()`s (proven by the replay test).

**Models:** `Profiles\IdentityRegistry` (+BelongsToWorkspace, hidden hash/ciphertext, masked accessor), `Profiles\OwnerProfile` / `ClientProfile` rebuilt (BelongsToWorkspace, SoftDeletes, encrypted casts, status enums, workspace/branch/registry/verifier/manager relations, `linkIdentity()`), `Profiles\ClientPreference` (+matchingCriteria/matchingCriteriaShape for BR-15), `Property\PropertyType`, `Profiles\Enums\{OwnerProfileStatus,ClientProfileStatus}`, `Profiles\Exceptions\InvalidProfileTransition`. `User::ownerProfile/clientProfile` HasOne replaced by `ownerProfiles()/clientProfiles()` HasMany + `ownerProfileIn()/clientProfileIn()` workspace-scoped helpers. `Island::clientProfiles()` + `PropertyType::clientProfiles()` reverse pivots for matching.

**Services:** `IdentityVault` (normalise/HMAC/AES-256-GCM encrypt/mask/find-or-create with race retry), `ProfileWorkspaceBackfill`, `IdentityBackfill` (+reverse), `ProfileBackfillValidator` (V1–V6), `PreferenceBackfill`, `ProfileLifecycle`, `RebuildSchema`.

**Controllers/routes:** Owner/Client controllers rebuilt — workspace-scoped 404s, registry write-through with BR-16 friendly 422, `sensitive_access` audit on every reveal, lifecycle endpoints, soft delete, default-preference provisioning/sync. `CreateNewUser` stamps workspace_id. `UserController::destroy` guards RESTRICT-referenced users with a friendly error. `lang/{en,no}/profiles.php` added (the Phase 2 `profiles.*` backend keys had no translations).

**Factories/seeders:** IdentityRegistryFactory (vault-produced), rebuilt Owner/ClientProfileFactory (workspace/branch/status-aware, composite-FK-safe states), ClientPreferenceFactory, PropertyTypeFactory; PropertyTypeSeeder (global, idempotent); ProfileDemoSeeder (roadmap §5.2 slice incl. the deliberate dual-role identity-sharing case); DatabaseSeeder wiring after BranchServiceAreaSeeder.

**Frontend:** status chips on Index pages, status/verified/identity-mask/managed-by blocks + verify/suspend/block/delete actions via PrimeVue ConfirmDialog groups on Show pages, i18n en+no. No new dashboard or fabricated metrics (schema-first policy).

## 6. Quality gates (actual results)

| Gate | Command | Result |
|---|---|---|
| Focused tests | `pest tests/Feature/Profiles` | 109 passed |
| Full suite | `pest` | **841 passed (3366 assertions)** — baseline 773 + 68 new/re-expressed; 0 regressions; 0 environmental failures (Imagick restored) |
| Pint | `pint --test` | PASS (478 files) |
| PHPStan | `phpstan analyse --no-progress` | 0 errors (level 5) |
| vue-tsc | `npx vue-tsc --noEmit` | clean |
| Vitest | `npx vitest run` | 252 passed (53 files) |
| Production build | `npm run build` | OK (pre-existing chunk-size warning only) |
| migrate:fresh --seed | dev SQLite | OK; dataset verified (2 owner profiles, 4 client profiles, 2 registry rows — dual-role shares one row, 4 default preference rows, pivots populated, ciphertext-only at rest) |

## 7. Deviation register (carried forward; nothing silent)

- **D1 — Vault key fallback (non-production).** AD-02 specifies dedicated keys; in production the vault hard-fails without `IDENTITY_ENCRYPTION_KEY` / `IDENTITY_BLIND_INDEX_KEY`. Dev/test derive purpose-separated keys from APP_KEY via domain-separated HKDF so the shipped test suite runs without env changes. The derived values are NOT the APP_KEY material itself. Production ops note: rotating the pepper requires rebuilding hashes from decrypted values (§10.3 of the design).
- **D2 — `client_profiles.preferred_islands` retained.** The final schema marked the column "parsed into the preference pivots, then dropped (R1 M-set)", but the approved 12-migration list contains no drop step, and the existing UI/tests still read it; dropping it would break the transitional surface before R4 matching exists. Parsed non-destructively now; drop deferred to R4's data-dictionary pass.
- **D3 — `create_own` registration without workspace skips profile creation** (previously created a workspace-less row). Workspace-scoped rows (workspace_id NOT NULL) cannot exist without a workspace; the owner onboarding path will create profiles when it provisions workspaces (tracked for R2).
- **D4 — Phase 2 tests re-expressed (approved breaking-change register §14.3):** global id-number uniqueness → workspace-scoped registry rule (BR-16); user-CASCADE profile deletion → RESTRICT + admin-friendly block + soft delete; profile 404 semantics membership-based → workspace-column-based; `OwnerProfile/ClientProfile` factories' `id_number` attribute → `withIdentity()` state.
- **D5 — Bank fields use the encrypted cast (APP_KEY), not the vault key.** FINAL-INTEGRATED-SCHEMA §9 specifies "encrypted casts" for bank data and reserves the dedicated key for the identity registry; the backfill accordingly writes `Crypt::encryptString` payloads so the model casts keep working unchanged. (Precursor M7 wording "encrypt in place" is satisfied through the cast's own encryption.)
- **D6 — SQLite rebuild mechanics.** The design anticipated copy-swap; implementation refines it: a backup table WITHOUT indexes is used so the canonical constraint names can be reused across the augment→finalize rebuilds (SQLite index names are global and survive `ALTER TABLE RENAME`). Each rebuild is transactional (Laravel default); down()s mirror it.
- **D7 — Owner B seeded `pending`** ("pending, later suspended" in the dataset design): suspension belongs to the later phase's demo flows; recorded so the dataset contract stays explicit.

## 8. Known limitations / deferred

- `BranchAccess::branchIdsFor` integration is deferred to R2 (UD-01 gate) as planned; profiles carry `branch_id` (nullable) behind composite FKs but branch-level visibility is not yet wired.
- Profile restore (un-trash) is a data operation, not a UI flow (AD-07 keeps restore manual; re-creation is blocked until restored).
- Preference rows for clients created before R1 in the dev DB: covered by the preference backfill (migration) and by ProfileDemoSeeder's housekeeping pass; named saved searches UI is R4 material.
- Matching itself is R4 (BR-15 already enforced statically at the schema/service level).

## 9. Recovery artifacts

`PHASE.patch` (combined diff), per-commit patches, and `PHASE.bundle` are produced into `download/phase-02-profiles-r1/` and verified restorable in a disposable worktree. Nothing has been pushed.
