# PHASE-LOG — Phase R3: Listings and availability (HOUSING_4_RAAJJE)

Branch: `phase04-r3-listings` · Base: `phase03-r2-property-foundation` tip `2c32390` (= `origin/dev` `c16b7ac` + 3 Phase-01 commits + 5 R1 commits + 6 R2 commits) · Test-first: `294bce4` · Implementation: `08c6670` · Docs: this commit

## 1. Objective

Implement Phase R3 per the approved design set (`download/phase-02-schema/`): `property_listings` + `listing_status_history`, the publication lifecycle with its four-condition gate, the three-state availability lockdown (no staff path to `rented`/`available` — R4/R6 own that axis), the `scopeSearchable` portal surface (published + available + unexpired), the `listings` module with `view/manage/publish listings`, and the demo dataset (one published/available, one reserved). No staff UI ships (schema-first policy).

## 2. Repository baseline (verified this session)

- `git fetch origin` clean; `origin/dev` unchanged at `c16b7ac` — the "dev updated" note has not landed as new remote commits (same situation R2 recorded). Local `dev` remains a stale divergent branch — untouched, per the no-destructive-operations rule.
- **Dependency check:** Phase 01 geography + R1 profiles + R2 property foundation are NOT merged into `origin/dev`; R3 therefore cuts from the R2 lineage (`phase03-r2-property-foundation` tip `2c32390`, a fast-forward descendant of `origin/dev`), never from a stale snapshot, never rebase/force/reset. The R3 commits sit cleanly on top of `2c32390`.
- R1 + R2 + Phase 01 work preserved untouched; no push; `main` untouched.
- Working environment: sandbox recycled — restored the static PHP 8.5.8 CLI from the static-php.dev **bulk** channel to `/home/z/php85-bulk/` (imagick + intl + zip present; the bare `common` bundle lacks imagick and fails 17 avatar/media/preview tests — see §6). `memory_limit` raised for the suite runs.

## 3. Execution decisions (roadmap-sanctioned)

- **UD-01 gate: CLOSED.** No branch-level authorization approval in scope — the module ships workspace-scoped only (`ListingPolicy` carries the workspace assertBelongs backstop; `branch_id` + its composite FK are in place for a later `BranchAccess::branchIdsFor` + `visibleTo`). Recorded as deviation R3-D1 (mirrors R2-D1).
- **No controllers in R3.** The roadmap's R3 block lists migrations, models/services, seeders, authorization and tests only — the schema-first frontend policy's "minimum surfaces" for R3 is the searchable scope itself (consumed by tests/seeders; the list/detail/portal UI belongs to the dashboard phase). Recorded as R3-D2.
- **`scopeSearchable` also excludes a lapsed `expires_at`** (not just `publication_status = expired`): search must never surface a dead offer in the window before the scheduled transition runs. Recorded as R3-D3.
- **`withdrawn` is terminal** (mirrors registration withdrawal): re-publication goes through `publish()` from suspended/expired only, with the full gate re-checked. A re-listed unit gets a fresh offer; history stays intact. Recorded as R3-D4.
- **`pending_approval` is vocabulary-complete but has no writer in R3** — the transition map (draft → pending_approval → published/withdrawn) is ready for the future owner-facing "request publication" portal flow, so it needs no schema surgery later. Recorded as R3-D5.
- **The seeder's reserved listing is stamped via `forceFill` + a documented history row** — the R4 ApplicationLifecycle owns the real reservation path; the demo dataset must not fake a lifecycle walk that does not exist yet, but must not leave state and history in disagreement either. Recorded as R3-D6.
- **Publication approval is manager-level.** Staff holds `view listings` + `manage listings` but NOT `publish listings` — that is the whole reason the third permission exists (Staff prepares offers; the Branch Manager's publish stamps `approved_by_user_id`). Admin/Branch Manager full; Receptionist view-only (walk-in inquiries reference live inventory); Owner/Client none (their read is identity-based via `ListingPolicy::viewOwn` — R1/R2 self-service pattern).
- **Status columns are not mass-assignable** (excluded from `$fillable`): the structural enforcement of "written only by the lease service in R6 — enforced by not exposing any staff path". The lifecycle uses `forceFill`; factories set defaults unguarded; the mass-assignment drop is proven by test.

## 4. Test-first evidence

- Checkpoint commit `294bce4` — **52 red tests** against the shipped R2 code (missing `App\Domains\Listings\*` classes and tables), exactly the documented expectation.
- Suites (final, all green — 52 passed, 216 assertions):
  - `ListingLifecycleTest` (18) — publish through the full gate, history walk with actor/reason, re-publish from suspended/expired (gate re-checked), every gate condition refused (property inactive ×3, property soft-deleted, unit inactive ×3, unit soft-deleted, ownership closed yesterday, ownership not yet started, owner pending/suspended, owner soft-deleted), suspend/withdraw reasons mandatory, withdraw from every non-terminal state, scheduled expire without actor, lapsed `expires_at` unsearchable, illegal transitions (published re-publish, draft suspend/expire, withdrawn terminal), `LST-ML-00001` reference allocation (per-workspace independence + counter), reference uniqueness (raw-insert UNIQUE proof).
  - `ListingAvailabilityTest` (7) — approved availability vocabulary (exactly five values), three-state structural sweep (no occupancy columns anywhere, no availability on units), searchable = published + available only (8-row matrix), lifecycle publication actions never touch availability, status columns silently discarded on mass assignment (create + update), reflection sweep proving no availability mutator on the lifecycle/model (scopes excluded), no availability transitions in the history.
  - `ListingStatusHistoryTest` (5) — append-only (no `updated_at` column, `UPDATED_AT = null`), chronological walk with actor + reason, system rows without actor, cascade delete with the listing, workspace scoping via context.
  - `ListingSearchVisibilityTest` (6) — branch A/B + cross-workspace search isolation from both sides, branch stamped + explicit filter with UD-01 gated (two branches of one workspace both visible), composite-FK raw-insert violation sweep (property/unit/owner/branch + history), anchor `UNIQUE(workspace_id, id)` on both tables, same reference string legal across workspaces, status-pair index present.
  - `ListingSeederTest` (5) — dataset contract (exactly 2 listings: one published/available Malé 2BR on the male branch, one published/reserved HUL unit on the hulhumale branch; `LST-ML-…`/`LST-HM-…` references; rent snapshot positive MVR), history documentation (publication walk + documented reservation), idempotency, counter alignment, prerequisite guard (no properties → skip, no exception).
  - `ListingAuthorizationTest` (7) — module registration (files OFF, `property_listing` alias), config fallback before the module row, morph map, permission matrix per role (incl. Editor = nothing), policy gates + Spatie team resolution + foreign-workspace denial + central-context denial, `viewOwn` via profile ownership (own yes / other owner no / soft-deleted profile loses the read).

## 5. Implementation summary

**Migrations (2, ordered `2026_06_10_*`):** `create_property_listings_table` → `create_listing_status_history_table`. The listing carries the `(workspace_id, id)` anchor, `UNIQUE(workspace_id, listing_reference)`, four workspace-safe composite RESTRICT FKs (property, unit, owner, branch), the search-facing `(workspace_id, publication_status, availability_status)` index plus rent/branch/unit indexes; `created_by` RESTRICT, `approved_by` SET NULL; NO soft delete (withdrawal/expiry are the terminal states). The history is append-only (`created_at` only) with a **composite child FK** `(workspace_id, listing_id) → property_listings(workspace_id, id)` CASCADE and its own anchor (R3-D7 — strengthened beyond §2.4.2's simple FK so children physically cannot cross workspaces, §8 doctrine). Verified: up → rollback (both) → re-up clean.

**Models:** `Listings\PropertyListing` (enum casts, activity log on the offer payload only — the status axes belong to the history; `canTransitionTo`/`assertTransitionTo` over the enum's transition map; `scopeSearchable`, `scopePublicationStatus`, `scopeAvailabilityStatus`) and `Listings\ListingStatusHistory` (append-only, `changer` relation). Both `BelongsToWorkspace` + `LogsActivity` (log name `property_listing` = the morph alias).

**Enums:** `ListingPublicationStatus` (the six approved values + the full transition map incl. the unwritten `pending_approval` path) and `ListingAvailabilityStatus` (the five approved values). `InvalidListingTransition` exception mapped to friendly 422s by future controllers, asserted at the service boundary here.

**Services:**
- `ListingLifecycle` — publish (gate checked INSIDE the transaction, `published_at` + `approved_by` stamped), suspend (published → suspended, reason mandatory), withdraw (any non-terminal → withdrawn, reason mandatory, terminal), expire (published/suspended → expired, NULL actor for scheduled runs), `assertPublishable` (the four conditions, soft-delete aware via withTrashed lookups), `allocateReference` (branch-segmented prefix over the workspace `listing` sequence). One append-only history row per transition.
- Reused `Property\ReferenceAllocator`/`AllocatedReference` unchanged (R2 infrastructure) — the `listing` sequence type already existed in the approved vocabulary.

**Authorization:** `listings` module row (files OFF, `property_listing` alias), `config/listings.php` (enabled + `LST-` reference scheme), `ModuleRegistry::configDefaults`, morph map alias, `Gate::policy(PropertyListing, ListingPolicy)`. Permissions `view/manage/publish listings` per the matrix (Admin + BM full; Staff view+manage; Receptionist view; Owner/Client/Editor none). `ListingPolicy::viewOwn` = identity-based read via the workspace-scoped owner profile (soft-deleted profile loses it).

**Seeders/factories:** `PropertyListingFactory` (composite-FK-safe: fresh property+unit stack anchored to the FINAL workspace, owner from the property's current ownership row, `withTrashed`-aware branch resolution for the gate tests; publication/availability state methods), `ListingStatusHistoryFactory` (`forListing` + `system`), `ListingDemoSeeder` wired into `DatabaseSeeder` after `PropertyDemoSeeder`.

## 6. Quality gates (actual results)

| Gate | Command | Result |
|---|---|---|
| Focused tests | `pest tests/Feature/Listings` | 52 passed (216 assertions) |
| Full suite | `pest` | **983 passed (4063 assertions)** — baseline 931 + 52 new; 0 regressions. Environment note: the first runs used the `common` static PHP bundle (no imagick) and failed 17 avatar/media/preview tests — reproduced identically on the pristine R2 baseline in a disposable worktree (11 + 6), then passed 132/132 with the `bulk` bundle (imagick/intl/zip). The only code-caused failure was `ProfileRebuildMigrationTest` (rollback wave 20 → 22, the R2-D4 precedent) — re-expressed and green. |
| Pint | `pint --test` | PASS (556 files; 4 auto-fixed in the Listings files, then clean) |
| PHPStan | `phpstan analyse --no-progress` | 0 errors |
| vue-tsc | `npx vue-tsc --noEmit` | clean (no frontend changes in R3) |
| Vitest | `npx vitest run` | 252 passed (53 files) |
| Production build | `npm run build` | OK (pre-existing chunk-size warning only) |
| migrate:fresh --seed | dev SQLite | OK; dataset verified: `LST-ML-00001` published/available (H4R-ML-00001 unit A-1, 12,500 MVR, male branch), `LST-HM-00002` published/reserved (H4R-HM-00002 unit A-1, 15,000 MVR, hulhumale branch), searchable = 1, history = 3 rows, listing counter = 2 |

## 7. Deviation register (carried forward; nothing silent)

- **R3-D1 — UD-01 remains gated (workspace-scoped authorization only).** No approval for branch-level authorization was in scope; the roadmap pre-authorizes this fallback with a recorded deviation. `branch_id` + composite FK are in place so `BranchAccess::branchIdsFor` + a `visibleTo` scope can land later without schema work.
- **R3-D2 — no staff UI in R3.** The roadmap's R3 block ships no controllers/routes; the lifecycle is exercised by tests + seeder. The list/detail/portal surfaces belong to the dashboard phase; permission/policy scaffolding is already in place.
- **R3-D3 — `scopeSearchable` excludes a lapsed `expires_at` before the scheduler runs.** The approved invariant says "expiry is a scheduled transition"; search additionally refuses dead offers immediately (the scheduler only updates the status).
- **R3-D4 — `withdrawn` is terminal.** The blueprint offers no `withdrawn → draft` re-open; a re-listed unit gets a fresh offer. One transition-map line changes if the owner wants re-opening.
- **R3-D5 — `pending_approval` has no writer yet.** Vocabulary-complete per §2.4.1 with a ready transition path; the owner-facing "request publication" flow is future work.
- **R3-D6 — the demo reservation is a `forceFill` stamp + history row.** The R4 ApplicationLifecycle owns the real `reserved` path; the seeder documents the decision instead of faking a lifecycle that does not exist.
- **R3-D7 — `listing_status_history` carries the composite child FK + the `(workspace_id, id)` anchor.** §2.4.2 sketches a simple `listing_id` FK (like R2's registration history); §8's isolation doctrine ("children physically cannot cross workspaces") is enforced structurally here instead — the raw-insert violation test proves it.
- **Carried from R2:** D1 (UD-01), D2 (terminal approved registration), D3 (`approved_property_id` RESTRICT), D4 (rebuild wave re-expression — extended again here, 20 → 22), D5 (SQLite ownership triggers), D6 (pending co-owner). **Carried from R1:** D1 vault key fallback, D2 `preferred_islands` retention (drop deferred to R4), D3 create_own registration profile provisioning, D5 bank fields via encrypted cast, D6 SQLite rebuild mechanics.

## 8. Known limitations / deferred

- R4 owns the `available → reserved` transition (application review approval) and R6 owns `reserved/rented → rented/available` (lease activation/termination) — until then no code path mutates availability (structurally proven).
- The scheduled expiry runner (a console command sweeping `published` rows past `expires_at` → `expire()` without actor) is a later-workstream job; the lifecycle method and the search exclusion are ready for it.
- Portal search endpoints (public listing browse) and the staff listing queue UI are the dashboard-phase work; `scopeSearchable` + `ListingPolicy` are their entire backend contract.
- `monthly_rent > 0` and lease-month bounds are FormRequest rules for the future listing endpoints (not DB CHECKs — not specified as such in the approved schema).

## 9. Recovery artifacts

`PHASE.patch` (combined diff), per-commit patches, and `PHASE.bundle` are produced into `download/phase-04-listings-r3/` and verified restorable in a disposable worktree. Nothing has been pushed.
