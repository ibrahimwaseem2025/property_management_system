# PHASE-LOG — Phase R2: Property foundation (HOUSING_4_RAAJJE)

Branch: `phase03-r2-property-foundation` · Base: `phase02-r1-identity-profiles` tip `ee808c2` (= `origin/dev` `c16b7ac` + 3 Phase-01 commits + 5 R1 commits) · Test-first: `1894d24` · Implementation: `0f5d8b1` · Re-express: `5459d8d` · Pint: `231c208` · Quality: `b12adb6`

## 1. Objective

Implement Phase R2 per the approved design set (`download/phase-02-schema/`): the registration workflow (ST-01), approved properties and units, dated ownership history, management agreements (the R7 fee-rule source), gallery metadata over `file_items`, the race-free `workspace_sequences` reference infrastructure, and BR-20 branch derivation. Registers the `properties` module (files capability ON, morph aliases `property` + `property_registration`).

## 2. Repository baseline (verified this session)

- `git fetch origin` clean; `origin/dev` unchanged at `c16b7ac` (the "dev updated" note did not land as new remote commits). Local `dev` remains a stale divergent branch — untouched, per the no-destructive-operations rule.
- **Dependency check:** Phase 01 geography and Phase R1 identity/profiles are NOT merged into `origin/dev`; R2 therefore cuts from the R1 lineage (fast-forward descendant of `origin/dev`), never from a stale snapshot, never rebase/force/reset. The R2 commits sit cleanly on top of `ee808c2`.
- R1 + Phase 01 work preserved untouched; no push; `main` untouched.
- Working environment: sandbox recycled — restored the static PHP 8.5.8 CLI build (bulk channel, imagick + intl) to `/home/z/php85/`; all test/QA runs use it with `memory_limit` raised.

## 3. Execution decisions (roadmap-sanctioned)

- **UD-01 gate: CLOSED.** No branch-level authorization approval was given in this workstream's scope, so per the roadmap's recorded fallback the module ships **workspace-scoped only** (`PropertyPolicy` carries the workspace assertBelongs backstop; `BranchAccess::branchIdsFor` + `visibleTo` remain deferred). Recorded as deviation R2-D1.
- **Registration statuses = the approved final set** (`draft | submitted | under_review | changes_requested | approved | rejected | withdrawn`): the blueprint's `archived` status is superseded by `withdrawn`, and `approved → under_review` (structural edit) is not re-opened in R2 — the roadmap's transition list is exactly submit/review/approve/reject/withdraw. Withdrawal is accepted from every pre-terminal state; an approved registration is terminal history (deviation R2-D2).
- **`approved_property_id` composite RESTRICT instead of SET NULL:** the approved wording (`FK → properties SET NULL`) is unreachable on the workspace-safe composite FK anyway (ON DELETE SET NULL would null `workspace_id` too); RESTRICT preserves the registration → property conversion evidence forever, consistent with the history rule (R2-D3).
- **Staff ("Specialist") provisioning decision:** Staff holds `view` + `manage` + `verify properties` — the property-specialist dashboard spec explicitly owns verification queues, property edits and quick-action verification. Receptionist is view-only; Owner/Client hold none (their portal access is identity-based self-service, like R1).

## 4. Test-first evidence

- Checkpoint commit `1894d24` — **90 red tests** against the shipped R1 code (missing classes/tables), exactly the documented expectation.
- Suites (final, all green — 90 passed, 481 assertions):
  - `ReferenceAllocatorTest` (9) — monotonic per (workspace, type), cross-workspace/type independence, DB uniqueness, lazy-create race retry, no lost increment after an interleaved bump, 50-allocation uniqueness, unknown-type/empty-prefix rejection, transactional join (no phantom burn).
  - `BranchDerivationTest` (8) — BR-20 deterministic single coverage, no-coverage refusal, BR-07 archived-branch refusal + reactivation, multi-branch candidates, archived excluded, foreign workspace invisibility, staff-adjustable with coverage/archival checks.
  - `PropertyRegistrationLifecycleTest` (15) — every ST-01 legal/illegal transition, BR-14 (no verified phone / pending / suspended / soft-deleted owner), resubmission re-check, approval atomicity (property + unit + ownership + `approved_property_id` + history), duplicate-conversion blocked (service + raw-insert UNIQUE backstop), rollback atomicity under a mid-transaction code collision, rejection reason required, history actor trail.
  - `PropertyModelTest` (10) — `UNIQUE(workspace_id, property_code)` with cross-workspace reuse, anchor composite-FK raw-insert violations, `UNIQUE(workspace_id, id)` presence on both tables, soft delete, unit codes unique per property, enum vocabularies, **three-state rule** (no occupancy/availability columns exist), BelongsToWorkspace scoping.
  - `PropertyOwnershipTest` (8) — dated current ownership, percentage bounds enforced at DB level (pg CHECK / SQLite triggers), undivided NULL shares, 60/40 co-ownership + current derivation, superseded rows kept forever, `valid_until > valid_from`, composite-FK workspace safety, RESTRICT on property force-delete.
  - `ManagementAgreementTest` (8) — percentage/fixed fee capture (U5), workspace-unique references, overlap rule (inside/enclosing/open-ended), adjacent + other-property ranges allowed, foreign-owner composite FK, active-mandate supersedes.
  - `PropertyMediaTest` (4) — metadata over `file_items`, one-primary-per-property (partial unique raw-insert proof), SET NULL history after file removal, CASCADE with the property (soft delete keeps, true delete cascades).
  - `PropertyRegistrationEndpointsTest` (12) — permission-gated queue (Branch Manager vs Receptionist 403), store + 422 validation, verify-permission gating, endpoint rejection reason, show payload, owner self-service create+submit, BR-14 friendly 422, foreign-owner 404s, foreign-workspace invisibility, full approval walk over HTTP.
  - `PropertyEndpointsTest` (10) — index/detail payloads (units, ownerships, agreements, media, ownership sum), unit create/update validation, Receptionist denial, media attach + two-primary 422, operational-status endpoint, foreign 404s.
  - `PropertiesIsolationTest` (2) — the two-workspace A/B matrix across all six tables + the raw-insert composite-FK violation sweep (with the documented note that a foreign ISLAND is NOT a violation — geography is global reference data).
  - `PropertySeederTest` (3) — the dataset contract (registration states, 1-unit Malé apartment, 3-unit Hulhumalé building, 60/40, percentage agreement, code scheme, coverage-derived branches), idempotency, counter monotonicity.
  - `PropertyAuthorizationTest` (5) — module registration (files ON, morph alias `property`), config fallback, morph-map aliases, the permission matrix per role, policy view/manage/verify + foreign-workspace denial.

## 5. Implementation summary

**Migrations (8, ordered `2026_06_09_*`):** `create_workspace_sequences_table` → `create_properties_table` → `create_property_units_table` → `create_property_registrations_table` → `create_property_registration_history_table` → `create_property_ownerships_table` → `create_property_management_agreements_table` → `create_property_media_table`. Every table carries the `(workspace_id, id)` anchor and workspace-safe composite FKs (RESTRICT for business history, CASCADE only for media metadata). Ownership bounds: pg CHECK constraints; SQLite BEFORE INSERT/UPDATE triggers raising ABORT (same enforcement on both engines). Media primary: partial unique index (`property_id WHERE is_primary`), the R1 dual-engine syntax. Verified: up → rollback (all 8) → re-up clean.

**Models:** `Property\{Property, PropertyUnit, PropertyRegistration, PropertyRegistrationHistory, PropertyOwnership, PropertyManagementAgreement, PropertyMedia, WorkspaceSequence}` — all `BelongsToWorkspace` + `LogsActivity` (sensitive-free log names), Property implements the `FileOwner` contract (`HasFiles`, `canManageFiles` = manage properties / manage all files / super-admin). 8 enums (`RegistrationStatus` carries the ST-01 transition map + `assertTransitionTo`), `InvalidRegistrationTransition` + `AllocationFailed`.

**Services:**
- `PropertyLifecycle` — the ST-01 machine. Submit (BR-14 gate: profile active + phone-verified + not trashed; BR-20 branch derivation, ambiguity left to staff), review (assign), approve (**one transaction**: property from the allocator's code → first unit `A-1` from the form → 100 % ownership dated from approval → `approved_property_id` → history; any failure rolls the whole walk back including the burned reference), reject (reason mandatory), request-changes, withdraw. Append-only history row per transition.
- `ReferenceAllocator` — lazy row creation with a bounded unique-violation retry; the increment is a single atomic `UPDATE … + 1` (Laravel `increment()`), never a stale read-then-write; joins the consumer's transaction (rolled-back consumers re-issue their value — no phantom burns); composes `H4R-ML-00001`-style references from `config/properties.php`.
- `BranchResolver` — coverage-based (`branch_service_areas` JOIN active branches), deterministic single-candidate resolution, `candidates()` for ambiguity, staff-chosen branches validated against coverage + BR-07.

**Authorization:** `properties` module row (files ON, `property` morph alias), `config/properties.php` (enabled + reference scheme incl. branch→segment map `male→ML`, `hulhumale→HM`, `villingili→VL`), `ModuleRegistry::configDefaults`, morph map (`property`, `property_registration`), `config/files.php` `allowed_owner_types` + the property entity-files routes. Permissions `view/manage/verify properties` seeded per the matrix (Admin + Branch Manager + Staff full; Receptionist view; Owner/Client none). `PropertyPolicy` registered via `Gate::policy`; controllers enforce permissions + the assertBelongs 404 pattern (existence-unknown 404 for non-viewers, permission 403 only where the row is legitimately visible).

**Backend:** 4 controllers — `PropertyRegistrationController` (index with status filter, store incl. the owner one-shot `submit` flag, show with history, update (draft/revision states only), submit/review/approve/reject/request-changes/withdraw/destroy-draft), `PropertyController` (index + search/filters, show with the full relationship payload, update, operational-status, soft destroy), `PropertyUnitController` (condition axis only — accepts neither availability nor occupancy), `PropertyMediaController` (attach/update/primary/remove with the friendly two-primary 422). `BroadcastsResourceChanges` on every mutation. Owners self-serve their own registrations via their workspace-scoped profile.

**Frontend:** `Pages/Properties/Registrations/Index.vue` (status chips + queue table), `Registrations/Show.vue` (owner submit/withdraw vs staff review/approve/reject/request-changes actions, address/attribute cards, history walk), `Properties/Index.vue` (search + operational-status filters), `Properties/Show.vue` (units table, dated ownership with current-sum, agreements with fee terms, gallery with primary management, property status switcher). Rail entries (`properties` group + registrations, module-gated), i18n `en`+`no` (`properties.*`, `rail.properties`), backend `lang/{en,no}/properties.php`.

**Factories/seeders:** 6 factories (composite-FK-safe via the kit's `afterMaking` + `getAttributes()` pattern, BranchServiceAreaFactory-style), `PropertyDemoSeeder` (registrations in draft/submitted/approved driven through the REAL lifecycle; the single-unit Malé apartment; the 3-unit Hulhumalé building; the 60/40 co-ownership incl. the pending-co-owner case; one percentage agreement; gallery rows) wired into `DatabaseSeeder` after `ProfileDemoSeeder`.

## 6. Quality gates (actual results)

| Gate | Command | Result |
|---|---|---|
| Focused tests | `pest tests/Feature/Property` | 90 passed (481 assertions) |
| Full suite | `pest` | **931 passed (3847 assertions)** — baseline 841 + 90 new; 0 regressions (R1's rebuild test re-expressed, see R2-D4) |
| Pint | `pint --test` | PASS (535 files) |
| PHPStan | `phpstan analyse --no-progress` | 0 errors (level 5) |
| vue-tsc | `npx vue-tsc --noEmit` | clean (one stray `}` in Show.vue found and fixed) |
| Vitest | `npx vitest run` | 252 passed (53 files) |
| Production build | `npm run build` | OK (pre-existing chunk-size warning only) |
| migrate:fresh --seed | dev SQLite | OK; dataset verified: 4 registrations (draft/submitted/approved ×2), 2 properties (`H4R-ML-00001` Malé 1 unit, `H4R-HM-00002` Hulhumalé 3 units), ownership sum 100 % (60/40), 1 percentage agreement, 3 media rows, counter = 2 |

## 7. Deviation register (carried forward; nothing silent)

- **R2-D1 — UD-01 remains gated (workspace-scoped authorization only).** No approval for branch-level authorization was in scope; the roadmap pre-authorizes this fallback with a recorded deviation. `branch_id` columns + composite FKs are in place so `BranchAccess::branchIdsFor` + `PropertyPolicy::visibleTo` can land later without schema work.
- **R2-D2 — ST-01 terminal `approved`:** the blueprint's `approved → archived` withdrawal (guard: no live lease) is not implemented; a converted registration is closed history and property retirement rides `operational_status = retired`. The blueprint's `approved → under_review` reopen is likewise deferred. Both are one-line transition-map changes when the owner wants them.
- **R2-D3 — `approved_property_id` RESTRICT (composite) instead of SET NULL** — see §3; preserves the conversion evidence, avoids the composite-SET-NULL workspace-id defect.
- **R2-D4 — R1's `ProfileRebuildMigrationTest` re-expressed:** the rollback wave count 12 → 20 (the R1 migrations are no longer the last N — R2's 8 sit after them). Semantics unchanged (roll back everything after Phase 01, plant legacy rows, replay); the migration-name assertions untouched. This follows the established re-expression precedent (breaking-change register §14.3).
- **R2-D5 — Ownership CHECKs on SQLite via triggers** (pg gets native CHECKs): SQLite cannot `ALTER TABLE ADD CONSTRAINT`; the triggers enforce the identical rules and keep the raw-insert violation tests honest on the test engine.
- **R2-D6 — Owner B co-owns while `pending`** (the 60/40 case): a pending PROFILE does not invalidate a recorded deed — the ownership row carries its own `verification_status` axis (`unverified` for B's deed). BR-14 gates submissions, not ownership history. Recorded so the dataset contract stays explicit alongside D7 from R1.
- **Carried from R1:** D1 vault key fallback (non-production), D2 `preferred_islands` retention (drop deferred to R4), D3 create_own registration profile provisioning (still tracked for the owner-onboarding workstream), D5 bank fields via encrypted cast, D6 SQLite rebuild mechanics.

## 8. Known limitations / deferred

- Listings/availability (R3), matching (R4), leases/occupancy derivation (R6) are later workstreams; the three-state separation is enforced structurally now (no columns to misuse).
- Ownership editing beyond the approval-created 100 % row is a data operation (seeder) + `Property::assertNoAgreementOverlap`-style service invariants; dedicated ownership endpoints belong to a later phase when the owner-management UX is specified.
- Media attach takes a `file_item_id` (validated in-workspace); the property show page's full entity-file browser UI rides the existing generic `<EntityFiles>` capability (files capability is ON, routes registered) — a richer gallery picker can reuse it later.
- `workspace_sequences.reset_period` is reserved (no yearly reset behaviour implemented).

## 9. Recovery artifacts

`PHASE.patch` (combined diff), per-commit patches, and `PHASE.bundle` are produced into `download/phase-03-properties-r2/` and verified restorable in a disposable worktree. Nothing has been pushed.
