# Phase R4 + R5 — Client acquisition & matching · Viewings & feedback

**HOUSING_4_RAAJJE** · Branch `phase05-r4-r5-acquisition-viewings` · Base: R3 tip `18cfec5` (`phase04-r3-listings`)

Schema + backend delivery of the acquisition funnel and the viewing/feedback layer. 7 commits, 90 files, +9039/−14 lines on the R3 base. **All patches verified by applying them in disposable worktrees before upload.**

## What ships

- **R4 — Client acquisition and matching** (`1294ff5` lineage): `client_inquiries`, `inquiry_status_history`, `match_runs`, `property_matches`, `rental_applications`, `application_status_history` + 4 `app_settings` migrations; `Acquisition\{ClientInquiry, MatchRun, PropertyMatch, RentalApplication}` + histories; `InquiryLifecycle` (ST-02, identification invariant), `MatchmakerService` + `RunMatchmakerJob` (BR-15 criteria lockdown, structured score/reasons, never mutates listings), `ApplicationLifecycle` (ST-03, BR-32/33 dual-engine partial unique + friendly 422, the reservation walk, `converted_to_lease` R6-only); `acquisition` module + policies + role grants; `AcquisitionDemoSeeder`.
- **R5 — Viewings and feedback** (`067a521` lineage): `viewings`, `viewing_status_history`, `viewing_feedback_categories` (+seeder), `viewing_feedback`, `viewing_feedback_reasons`; `Viewings\{Viewing, ViewingFeedback, ViewingFeedbackCategory, ViewingStatusHistory}`; `ViewingLifecycle` (ST-04, BR-40/41/42/44/45, escort-collision window), `OwnerInsightsQuery` (BR-43/45/46 payload-key discipline, minimum-n withholding); BAC matrix (Receptionist schedule-only); `ViewingDemoSeeder`.
- **Suite repairs** (`07e2b9c`, `433be57`): `demoWorkspace()` hoisted into `tests/Pest.php` (duplicate declarations made the full-suite load fatal); profile-rebuild rollback wave re-expressed 22 → 37 migrations.
- **Quality gates** (`1994be0`): PHPStan level 5 clean (23 findings fixed properly), Pint clean.
- **Docs** (`3c2194f`): `docs/phases/phase_05_acquisition/{acquisition.md, viewings.md, PHASE-LOG.md}` — data-dictionary §5 rewrite, receptionist queue notes, owner-dashboard data-source note, deviation register R4-D1..D5 / R5-D1..D3 / Delivery-D1.

## Apply

**If your tree already carries Phase 01 → R3** (i.e. you applied the phase-01..04 patches):

```bash
git am 0001-*.patch 0002-*.patch 0003-*.patch 0004-*.patch 0005-*.patch 0006-*.patch 0007-*.patch
# or, to land the whole phase as one commit:
git apply PHASE.patch && git add -A && git commit -m "Phase R4-R5 — acquisition, viewings, feedback"
```

**If your tree is at bare `origin/dev` (`c16b7ac`)** — applies the entire lineage (Phase 01 + R1 + R2 + R3 + R4/R5):

```bash
git apply PHASE-with-prerequisites.patch
```

**If you use the bundle** (requires the R3 tip `18cfec5` in your repo):

```bash
git fetch PHASE.bundle 'refs/heads/phase05-r4-r5-acquisition-viewings:refs/remotes/origin-r4r5/phase05-r4-r5-acquisition-viewings'
git checkout phase05-r4-r5-acquisition-viewings
```

## Verification summary (executed, not assumed)

- R4/R5 domain suites: **109/109 green** (75 acquisition + 34 viewings, 454 assertions).
- Full suite at the delivery tip: **1075 passed / 17 failed** — every failure is the sandbox's missing PHP `imagick` extension (avatars, previews, uploads) and is **proven pre-existing** by identical failures at the R3 base; on an imagick-equipped environment expect the full suite green.
- PHPStan level 5: clean. Pint: clean. `migrate:fresh --seed`: single pass; cumulative dataset = 2 inquiries, 1 match run (+2 matches), 1 application, 2 viewings, 1 feedback, 7 categories.
- `ProfileRebuildMigrationTest` replays the whole 37-migration upgrade path (R1→R5) over legacy rows, green.

## Scope notes

- **No controllers/routes** — schema-and-backend delivery per assignment objective; services are the integration surface (see `docs/phases/phase_05_acquisition/PHASE-LOG.md` §3, R4-D2).
- **R6 (leases) is explicitly excluded.** The R6 lease test files that the previous combined checkpoint bundled are NOT in this patch — the delivered tree's full suite stays green. R6 will ship its own test-first checkpoint per the per-phase convention. `RentalApplication::lease()` lands with R6 (R4-D3).
- UD-01 branch-level authorization remains gated (workspace-scoped only), carried from R2-D1/R3-D1.
