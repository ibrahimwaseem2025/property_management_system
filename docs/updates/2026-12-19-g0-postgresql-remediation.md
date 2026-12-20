# G-0 and PostgreSQL remediation — completion record (D-5 / D-6)

**Date:** 2026-12-19
**Status:** COMPLETED (fixes shipped at `origin/dev` @ `a4234f3`; live
PostgreSQL 17.5 execution evidence recorded below on 2026-12-19)

This record consolidates the two remediation workstreams so the project
history no longer depends on out-of-repo audit notes.

---

## 1. G-0 — `AppSetting` cache staleness (D-5)

**Defect.** `AppSetting::current()` cached the model with
`rememberForever`. After a schema/settings migration added new setting
columns, existing cache entries kept serving the old attribute set — new keys
were absent on incrementally upgraded environments, producing the BR-53
tenure-boundary `0–0` regression observed during the Dec-10 audit.

**Fix (shipped `a4234f3`).** `AppSetting::current()` now caches a
**versioned payload** (`CACHE_VERSION = 2`) and validates it on every read
with `isUsableCachePayload()`:

- a cached entry whose keys do not cover the current attribute set is
  **forgotten and reloaded from the database**;
- legitimate `null` values are preserved (presence is checked per key, not
  truthiness);
- the write-through invalidation on save is unchanged.

**Test coverage (shipped).** `tests/Feature/Settings/AppSettingCacheTest.php`
(8 tests): legacy-entry recovery, custom-value recovery, null preservation,
singleton recreation, write-through invalidation. Scenario regression:
`tests/Feature/Acquisition/ApplicationLifecycleTest.php` plants a stale
pre-migration cache entry and proves a 12-month application is accepted while
0/121 stays rejected.

## 2. PostgreSQL remediation family (D-6)

| Fix | File | Defect addressed |
|---|---|---|
| Anchor migration ordering | `2026_06_11_000150_add_workspace_anchor_to_client_preferences_table.php` (owns `UNIQUE(workspace_id, id)` **before** the R4 consumers) + `2026_06_11_100100` kept as an idempotent no-op for databases that already recorded it | PostgreSQL 42830 (FK references non-unique constraint): `match_runs`/`property_matches` composite FKs to `client_preferences(workspace_id, id)` were created before the anchor existed — the Docker restart-loop trigger (diagnosis preserved in `docs/updates/docker-restart-loop-migration-fix-plan.md`) |
| Dual-engine partial unique indexes | `2026_06_08_000700_create_client_preferences_table.php`, `2026_06_09_000700_create_property_media_table.php` | PostgreSQL 42883 boolean-literal mismatch in `CREATE UNIQUE INDEX ... WHERE is_default` |
| Aggregate validation | `app/Domains/Profiles/Services/ProfileBackfillValidator.php` | PostgreSQL 42703 (`havingRaw` reference) |
| Pulse cache wiring | `config/cache.php` (Redis serializable allowlist), `.env.example` (`PULSE_CACHE_DRIVER=redis`) | phpredis serializer round-trip failures on memoized dashboard reads |

## 3. Live PostgreSQL 17.5 execution evidence (2026-12-19)

Environment: portable PostgreSQL **17.5** (unprivileged scratch cluster,
`127.0.0.1:5433`, disposable database `h4r_test`, extension `pg_trgm 1.6`
enabled). Command:

```
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5433 DB_DATABASE=h4r_test \
  php artisan migrate:fresh --seed --force
```

Result: **exit 0** — all migrations ran, all 13 seeders completed
(`Dropping all tables … 99.86ms DONE`; 144 execution steps logged).

Post-execution catalog verification (`pg_catalog`):

| Check | Result |
|---|---|
| Tables in `public` | 95 |
| Partial unique indexes | **exactly the 8 expected**: `client_preferences_one_default_per_client`, `leases_one_live_per_unit`, `management_fees_one_active_per_period`, `owner_payouts_one_live_per_period`, `payments_external_reference_dedup`, `property_media_one_primary_per_property`, `rent_schedules_one_live_per_period`, `rental_applications_one_open_per_client_unit` |
| `pg_trgm` GIN indexes | 9 (equipment ×3, users ×3, workspaces ×2, file_items ×1, equipment_categories ×1) |
| CHECK constraints | 18 |
| Composite (multi-column) foreign keys | 40+ workspace-safe FKs (all cross-entity references to anchored parents) |
| Invalid (`NOT VALID` / failed) indexes | 0 |
| Preference deletion semantics (D-8) | deleting a preference still referenced by `match_runs` fails with `null value in column "workspace_id" … violates not-null constraint`; unreferenced rows delete cleanly — *delete-blocked-while-referenced* on both engines |

## 4. Verification caveat (honest scope)

The run above proves **migration implementation + successful execution** on
PostgreSQL 17. The remaining layer — running the **full Pest suite against
PostgreSQL** (H1.5) with the engine-adapted integrity suites (H1.2) — is
delivered and executed by the W1 patches; see
`docs/updates/2026-12-19-postgresql-17-verification.md` for that evidence.
The three layers must be claimed separately: implementation ≠ execution ≠
full compatibility testing.
