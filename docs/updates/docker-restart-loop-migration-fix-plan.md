# Remediation Plan: Docker restart loop + PostgreSQL migration failure

**Project:** HOUSING_4_RAAJJE (Laravel 13, PHP 8.5, Docker Compose, PostgreSQL 17)
**Plan file:** relocated from `.kilo/plans/1797451225396-docker-restart-loop-migration-fix.md` to `docs/updates/docker-restart-loop-migration-fix-plan.md` (H0.1 doc hygiene, 2026-12-19)
**Status:** PLAN MODE ONLY — read-only investigation complete; no source or DB changes made.

---

## A. Executive diagnosis

Two distinct root causes:

1. **PostgreSQL schema/migration defect (the trigger).** `2026_06_11_000200_create_match_runs_table.php` adds a composite foreign key
   `match_runs_workspace_preference_fk`:
   ```sql
   FOREIGN KEY (workspace_id, client_preference_id)
   REFERENCES client_preferences (workspace_id, id)
   ```
   PostgreSQL requires `client_preferences(workspace_id, id)` to be covered by a UNIQUE constraint. `client_preferences` has `id` as PK but NO `UNIQUE(workspace_id, id)`. The migration that adds that anchor,
   `2026_06_11_100100_add_workspace_anchor_to_client_preferences_table.php`, is timestamped **after** `match_runs` (`100100` > `000200`), so on a fresh database the anchor does not exist yet when `match_runs` is created → `SQLSTATE[42830]`. The same defect affects `property_matches` (`2026_06_11_000300`), which references the same `client_preferences(workspace_id, id)` composite.

2. **Docker restart-loop mechanism (the amplifier).** `docker/entrypoint.sh` uses `set -e` then runs `php artisan migrate --force` (line 14, the ONLY migration-execution hook). When the migration fails, `set -e` aborts the entrypoint, `exec "$@"` (supervisord) never runs, and the container exits. `docker-compose.yml` sets `app: restart: unless-stopped`, so Docker restarts the container, the entrypoint re-runs the same failing migration, and the loop repeats forever. Postgres/redis readiness IS checked (`depends_on: service_healthy`), and the Dockerfile HEALTHCHECK probes `/up` (DB+Redis via `DiagnosingHealth` listener).

Workspaces / tenancy / Spatie team scoping are **not** involved in the defect and must be preserved. `client_profiles` already gets `workspace_id` + `UNIQUE(workspace_id, id)` from `2026_06_08_000600_finalize_profiles.php` (runs before `client_preferences` and `match_runs`), so the `match_runs`→`client_profiles` composite FK is valid; only `client_preferences` is missing its anchor.

---

## B. Confirmed repository findings

| # | File:line | Finding |
|---|-----------|---------|
| 1 | `docker-compose.yml:6` | `app: restart: unless-stopped` |
| 2 | `docker-compose.yml:23-27` | `app` waits on `postgres`/`redis` `service_healthy` before starting |
| 3 | `docker/entrypoint.sh:2` | `set -e` |
| 4 | `docker/entrypoint.sh:14` | `php artisan migrate --force` — the ONLY migration-execution hook |
| 5 | `docker/entrypoint.sh:48` | `exec "$@"` → starts supervisord only if entrypoint succeeds |
| 6 | `docker/supervisord.conf:17-120` | php-fpm, vite, nginx, reverb, horizon, pulse, scheduler under supervisord |
| 7 | `Dockerfile:110-111` | Container HEALTHCHECK `curl /up` (DB+Redis probe via `AppServiceProvider.php:269`) |
| 8 | `Dockerfile:113` | `ENTRYPOINT ["entrypoint.sh"]` |
| 9 | `database/migrations/2026_06_08_000600_finalize_profiles.php:86-87,116-117` | Adds `workspace_id` + `UNIQUE(workspace_id, id)` (`client_profiles_workspace_id_id_anchor`) to `client_profiles` — runs **before** `match_runs` |
| 10 | `database/migrations/2026_06_08_000700_create_client_preferences_table.php:26-47` | Creates `client_preferences` WITHOUT `UNIQUE(workspace_id, id)`; only has partial unique index on `(client_profile_id) WHERE is_default` |
| 11 | `database/migrations/2026_06_11_000200_create_match_runs_table.php:25-27,36-40` | `match_runs.workspace_id` is `foreignId()` → NOT NULL; `client_preference_id` is `unsignedBigInteger()->nullable()`. Has own `UNIQUE(workspace_id, id)` (line 36). FK to `client_profiles(workspace_id, id)` uses `restrictOnDelete()` (line 38). FK to `client_preferences(workspace_id, id)` uses `nullOnDelete()` (line 40) → tries to NULL NOT NULL `workspace_id`. |
| 12 | `database/migrations/2026_06_11_000300_create_property_matches_table.php:25-28,47-48` | `property_matches.workspace_id` NOT NULL; `client_preference_id` nullable. FK to `client_preferences(workspace_id, id)` uses `nullOnDelete()` (line 48). |
| 13 | `database/migrations/2026_06_11_100100_add_workspace_anchor_to_client_preferences_table.php:22` | Adds `UNIQUE(workspace_id, id)` to `client_preferences`, but timestamp `100100` is AFTER `match_runs` `000200` — too late on both fresh and existing DBs |
| 14 | Git `665d823` "Phase R4-R6 — acquisition, viewings, leases (squashed delta)" | Introduced both `create_match_runs_table` (`000200`) and `add_workspace_anchor_to_client_preferences_table` (`100100`) in the same squashed commit, anchor ordered after dependents |
| 15 | Git `10f011a` "Phase R1 — Identity and portal profiles" | Introduced `create_client_preferences_table` (`000700`) without anchor |
| 16 | `database/migrations/2026_06_03_100100_create_client_profiles_table.php` | Original `client_profiles` has NO `workspace_id`; anchor added later by `finalize_profiles` |
| 17 | Migration timestamps (same-day ordering): `000600` finalize_profiles < `000700` create_client_preferences < `000200` create_match_runs < `000300` create_property_matches < `100100` add_anchor | `match_runs`/`property_matches` execute before anchor → 42830 |
| 18 | `tests/Feature/Profiles/ProfileRebuildMigrationTest.php:94` | Rolls back 42 steps then `Artisan::call('migrate')` — would fail at `match_runs` on the defect |
| 19 | `tests/Feature/Acquisition/MatchRunTest.php` | Behavioural tests for match runs/preferences; assume schema loads |
| 20 | `.env.example:27-32` | `DB_CONNECTION=pgsql`, host `postgres`, database `starter` |
| 21 | `docker-compose.yml:30` | `postgres:17-alpine` → PostgreSQL 17 |
| 22 | Migration convention | `foreignId()` without `->nullable()` = NOT NULL; `->nullable()` added explicitly where needed |

**Discrepancy resolution:** The `client_preferences` creation migration **exists** (`2026_06_08_000700_create_client_preferences_table.php`). It was not deleted/moved; it simply lacks the `UNIQUE(workspace_id, id)` anchor, and the separate anchor migration is ordered after the dependent `match_runs` migration.

**Partial-failure state (affected existing database):**
- `migrations` table: entries up through `create_client_preferences_table` recorded; `create_match_runs_table` (`000200`), `create_property_matches_table` (`000300`), and `add_workspace_anchor` (`100100`) NOT recorded (they failed/rolled back or never ran).
- `client_preferences` table: exists WITHOUT anchor.
- `match_runs` / `property_matches` tables: do NOT exist.
- Retrying migrate re-attempts `000200` → 42830 → rolls back → not recorded → infinite loop on container restart.

---

## C. Root-cause explanation

**Database:** A composite foreign key `REFERENCES client_preferences (workspace_id, id)` requires `client_preferences(workspace_id, id)` to be unique. `id` is the PK (unique alone), but PostgreSQL needs an explicit unique index on the exact composite `(workspace_id, id)` to service a composite FK referencing it. That constraint is added by migration `100100`, which runs **after** `match_runs` (`000200`) and `property_matches` (`000300`) due to timestamp ordering. PostgreSQL wraps each migration in a transaction, so the failed migration rolls back and is **not** recorded; every retry re-attempts and fails identically.

**Deletion semantics:** `nullOnDelete()` on composite FK `(workspace_id, client_preference_id)` generates `ON DELETE SET NULL` for **all** FK columns. `workspace_id` is NOT NULL on both `match_runs` and `property_matches` → PostgreSQL would attempt to NULL it → constraint violation on delete. PostgreSQL 17 does **not** support column-specific `ON DELETE SET NULL (col)` syntax; `ON DELETE SET NULL` applies to all FK columns uniformly. The documented business intent (migration comment: "SET NULL when the row is ever deleted") is detach-on-delete for the preference reference while keeping `workspace_id` intact. Achieving column-specific behavior on PostgreSQL requires either (a) a trigger, or (b) accepting `ON DELETE RESTRICT` which blocks deletion of a preference still referenced by a run/match. **This is an open technical decision** — see risk K.1. RESTRICT is NOT assumed correct without explicit business confirmation.

**Container:** `entrypoint.sh` `set -e` + `migrate --force` non-zero exit → entrypoint aborts → supervisord never starts → container exits → `restart: unless-stopped` restarts → infinite loop. Migration failure is visible in logs but the restart policy converts a one-shot error into a permanent loop.

---

## D. Proposed architecture

- Keep migrations in the entrypoint (existing, smallest-change pattern). The migration fix makes `migrate --force` succeed, eliminating the restart loop.
- Keep `restart: unless-stopped` for the app container. Optionally (defensive refinement) use `restart: on-failure:N` so a future migration failure stops after N attempts instead of looping forever; failure stays visible via `docker compose ps`/`logs`. Do **not** suppress migration errors (`|| true`) and do **not** start the app against an incomplete schema.
- No new one-shot migration service required (smallest reliable architecture).
- Health checks unchanged — `/up` already probes DB+Redis; `depends_on: service_healthy` ensures postgres is ready before the app container starts.

---

## E. Database remediation

### Migration ordering strategy

Migration files run in **timestamp order**. The constraint is: the anchor (`UNIQUE(workspace_id, id)` on `client_preferences`) must exist **before** `match_runs` (`000200`) and `property_matches` (`000300`) create their composite FKs referencing it.

Two migrations manage the anchor — both idempotent, same index name `client_preferences_workspace_id_id_anchor`:

- **NEW** `2026_06_11_000100_add_workspace_anchor_to_client_preferences_table.php` (runs before `000200`)
- **EXISTING** `2026_06_11_100100_add_workspace_anchor_to_client_preferences_table.php` (runs after `000300`, unchanged filename — not renamed or removed)

### Exact changes

**1. NEW file: `database/migrations/2026_06_11_000100_add_workspace_anchor_to_client_preferences_table.php`**

```php
return new class extends Migration
{
    public function up(): void
    {
        if (! $this->anchorExists()) {
            Schema::table('client_preferences', function (Blueprint $table): void {
                $table->unique(['workspace_id', 'id'], 'client_preferences_workspace_id_id_anchor');
            });
        }
    }

    public function down(): void
    {
        if ($this->anchorExists()) {
            Schema::table('client_preferences', function (Blueprint $table): void {
                $table->dropUnique(['workspace_id', 'id']);
            });
        }
    }

    protected function anchorExists(): bool
    {
        return (bool) DB::select(sprintf(
            "SELECT 1 FROM pg_indexes WHERE schemaname = 'public' AND tablename = 'client_preferences' AND indexname = 'client_preferences_workspace_id_id_anchor'"
        )) !== [];
    }
};
```

**2. `database/migrations/2026_06_11_100100_add_workspace_anchor_to_client_preferences_table.php`** — retain filename; make `up()`/`down()` idempotent using the same `anchorExists()` catalog check. Do not rename or remove — its migration identity may already be recorded in other environments.

**3. `database/migrations/2026_06_11_000200_create_match_runs_table.php`**

Replace `->nullOnDelete()` on `match_runs_workspace_preference_fk` (line 40). Since PostgreSQL `ON DELETE SET NULL` applies to all columns and `workspace_id` is NOT NULL, the raw-SQL column-specific `SET NULL ("client_preference_id")` syntax is **not valid PostgreSQL** — see risk K.1. Replace with `->restrictOnDelete()` (blocks deletion of a preference referenced by a run) OR defer the deletion-semantics decision pending business confirmation. For the plan: use `restrictOnDelete()` as the PostgreSQL-safe default and document that it must be confirmed against the business requirement.

Replace lines 39-40:
```php
$table->foreign(['workspace_id', 'client_preference_id'], 'match_runs_workspace_preference_fk')
    ->references(['workspace_id', 'id'])->on('client_preferences')->nullOnDelete();
```
with:
```php
$table->foreign(['workspace_id', 'client_preference_id'], 'match_runs_workspace_preference_fk')
    ->references(['workspace_id', 'id'])->on('client_preferences')->restrictOnDelete();
```

Keep `restrictOnDelete()` on `match_runs_workspace_client_fk` (line 38) — `client_profiles` has its anchor (from `finalize_profiles`), so that FK is valid.

**4. `database/migrations/2026_06_11_000300_create_property_matches_table.php`**

Same replacement for `property_matches_workspace_preference_fk` (line 48): `nullOnDelete()` → `restrictOnDelete()`. `property_matches.client_preference_id` is nullable (line 28); `workspace_id` is NOT NULL.

### Migration ordering — fresh vs existing

**Fresh PostgreSQL install:**
1. `2026_06_08_000600_finalize_profiles` → `client_profiles` gets `workspace_id` + anchor
2. `2026_06_08_000700_create_client_preferences_table` → `client_preferences` created (no anchor yet)
3. `2026_06_11_000100_add_workspace_anchor_to_client_preferences_table` (NEW) → adds `UNIQUE(workspace_id, id)` anchor
4. `2026_06_11_000200_create_match_runs_table` → creates `match_runs`, FKs succeed (anchor exists)
5. `2026_06_11_000300_create_property_matches_table` → creates `property_matches`, FKs succeed (anchor exists)
6. `2026_06_11_100100_add_workspace_anchor_to_client_preferences_table` → idempotent skip (anchor already exists)

**Existing database where `100100` already recorded:**
1. `000700` recorded → skipped. `client_preferences` exists without anchor.
2. `000100` (NEW) NOT recorded → runs → adds anchor.
3. `000200` NOT recorded → runs → creates `match_runs` with FKs (anchor exists).
4. `000300` NOT recorded → runs → creates `property_matches` with FKs (anchor exists).
5. `100100` recorded → skipped.

**Existing database where `100100` is pending:**
1. `000700` recorded → skipped. `client_preferences` exists without anchor.
2. `000100` (NEW) NOT recorded → runs → adds anchor.
3. `000200` NOT recorded → runs → creates `match_runs` with FKs.
4. `000300` NOT recorded → runs → creates `property_matches` with FKs.
5. `100100` NOT recorded → runs → idempotent skip (anchor already exists).

**Affected database (partial failure):**
- `000700` recorded → skipped. `client_preferences` exists without anchor.
- `000200`/`000300`/`100100` NOT recorded → all run in order above → schema converges.

### Duplicate prevention

Both anchor migrations check `pg_indexes` before creating the unique index; creation is skipped if the index already exists. Do **not** use `|| true` or blanket error suppression — the catalog check prevents duplicate-index errors without swallowing unrelated failures. `down()` checks the same catalog before dropping.

### Deletion semantics — consequences (`restrictOnDelete()`)

- Deleting a `client_preferences` row referenced by `match_runs`/`property_matches` → blocked (`QueryException`) until referencing runs/matches are removed. `workspace_id` is never nulled — NOT NULL satisfied.
- Deleting a workspace → `match_runs`/`property_matches` rows CASCADE-deleted (via `workspace_id` → `cascadeOnDelete()`), which clears the restrict before preference deletion.
- Traceability preserved: runs/matches keep their workspace context even after preference removal.
- **Open decision:** if the business requires SET-NULL-on-delete for `client_preference_id` only, a PostgreSQL trigger or application-level pre-delete cleanup is required (PostgreSQL does not support column-specific ON DELETE). See risk K.1.

---

## F. Docker remediation

- **Primary fix:** the database correction above (migration succeeds → entrypoint completes → supervisord starts → loop stops).
- **Defensive refinement (recommended, optional):** change `docker-compose.yml` `app.restart` from `unless-stopped` to `on-failure:5`. Bounds restart attempts; a persistent migration failure leaves the container stopped and visible in `docker compose ps` rather than looping forever. Keep `depends_on: service_healthy` for postgres/redis. Do not add `|| true` to migrate.
- No entrypoint change required unless the team wants migrate errors to surface more clearly; `set -e` already fails fast, which is correct.
- Health check: unchanged (Dockerfile `/up` + `DiagnosingHealth` DB+Redis probe). Confirm compose-inherited healthcheck is active.

Files to touch in this phase: `docker-compose.yml` (only if adopting the defensive restart-policy refinement).

---

## G. Files to modify

1. **NEW** `database/migrations/2026_06_11_000100_add_workspace_anchor_to_client_preferences_table.php` — new early idempotent anchor migration (runs before `000200`/`000300`).
2. `database/migrations/2026_06_11_100100_add_workspace_anchor_to_client_preferences_table.php` — make `up()`/`down()` idempotent via `pg_indexes` catalog check; filename unchanged.
3. `database/migrations/2026_06_11_000200_create_match_runs_table.php` — `nullOnDelete()` → `restrictOnDelete()` on `match_runs_workspace_preference_fk` (line 40).
4. `database/migrations/2026_06_11_000300_create_property_matches_table.php` — `nullOnDelete()` → `restrictOnDelete()` on `property_matches_workspace_preference_fk` (line 48).
5. `docker-compose.yml` (optional defensive) — `app.restart: unless-stopped` → `on-failure:5`.

No model, controller, policy, workspace, branch, or Spatie-permission files require changes — tenant isolation is unaffected.

---

## H. Implementation sequence

1. Verify current DB migration state on a non-production copy (read-only): inspect `migrations` table, confirm `client_preferences` exists without anchor, confirm `match_runs`/`property_matches` absent and unrecorded.
2. Create new migration file `2026_06_11_000100_add_workspace_anchor_to_client_preferences_table.php`.
3. Edit `100100` anchor migration to be idempotent.
4. Edit `000200` match_runs migration (`nullOnDelete` → `restrictOnDelete`).
5. Edit `000300` property_matches migration (`nullOnDelete` → `restrictOnDelete`).
6. Run `vendor/bin/pint` on changed files.
7. Fresh-install verification: `php artisan migrate:fresh` on a scratch PostgreSQL DB → confirm `match_runs` and `property_matches` create without 42830; confirm `client_preferences` has `UNIQUE(workspace_id, id)`.
8. Existing-database verification: on a copy of the current DB (match_runs absent), run `php artisan migrate` → confirm `000100` adds anchor then `000200`/`000300` succeed; no duplicate-index error.
9. Apply optional Docker refinement (`docker-compose.yml` restart policy) if adopted.
10. Run test suite (see I).
11. `vendor/bin/pint --test`, `vendor/bin/phpstan`, `npm run typecheck`, `npm test` (CI: `make test-all`).

---

## I. Testing strategy

Commands via `docker compose exec app php artisan test` (serial or `--parallel`); JS via `npm test`.

1. **Fresh database migration:** `migrate:fresh` → all migrations including `match_runs`/`property_matches` succeed; no 42830. `client_preferences` has `UNIQUE(workspace_id, id)`.
2. **Existing database migration:** migrate against a copy where `match_runs` is absent → `000100` adds anchor, `match_runs`/`property_matches` succeed; no duplicate-index error.
3. **Composite FK enforcement (cross-workspace rejection):** insert a `match_runs` row with `(workspace_id, client_preference_id)` referencing a `client_preferences` row in a *different* workspace → expect `QueryException`. Same for `property_matches`.
4. **Preference deletion behaviour (RESTRICT):** delete a `client_preferences` row referenced by a `match_run` → expect `QueryException` (restricted). Delete an unreferenced preference → succeeds.
5. **Workspace cascade delete:** delete a workspace → `match_runs`/`property_matches` rows cascade-deleted; then preference deletion unblocked.
6. **Docker startup:** `docker compose up -d --build app` → container stays up, supervisord starts, `/up` healthcheck passes, no restart loop.
7. **Migration failure handling:** (simulate on scratch DB) deliberate migration error → entrypoint exits non-zero, container does not silently run; with `on-failure:N` it stops after N attempts (if adopted).
8. **Application health:** `curl /up` returns 200; php-fpm/nginx/reverb/horizon under supervisord.
9. **No repeated migration execution:** after successful start, second `docker compose restart` does not re-run migrations (already recorded); `migrations` table unchanged.

**SQLite vs PostgreSQL testing:** The Pest suite runs on SQLite by default (`config/database.php:20`). SQLite enforces FKs (`foreign_key_constraints=true`) and can verify schema creation, FK presence, and cross-workspace rejection. However, SQLite does **not** verify PostgreSQL-specific deletion semantics. The RESTRICT behavior is common to both engines. If column-specific SET NULL is later implemented via a PostgreSQL trigger, that behavior must be verified against a real PostgreSQL 17 database — not SQLite.

**Recommended new Pest tests** (regression guard for 42830):
- `tests/Feature/Acquisition/MatchRunAnchorTest.php`: fresh migrate creates `match_runs` with composite FK; cross-workspace insert throws `QueryException`; preference delete is RESTRICTed when referenced.
- `tests/Feature/Acquisition/PropertyMatchAnchorTest.php`: same for `property_matches`.
- `tests/Feature/Profiles/ClientPreferenceAnchorTest.php`: `client_preferences` has `UNIQUE(workspace_id, id)` after migrate.

The existing `ProfileRebuildMigrationTest` replays these migrations — confirm it currently fails (verifies defect) and passes after the fix.

---

## J. Data protection and rollback

- **Never** `migrate:fresh`, `db:wipe`, `migrate:reset`, or delete Docker volumes (`postgres-data`).
- Migration `down()` methods available for rollback: `match_runs`/`property_matches` drop their tables (including FKs); both anchor migrations drop the unique index if it exists. Roll back only on a database copy first.
- **Migration-history compatibility:** The new `000100` migration has a fresh name not previously recorded, so it is safe to add on any database where `100100` is recorded, pending, or unrecorded. Retaining `100100` unchanged in identity (filename) preserves migration-history compatibility with environments that have already recorded it. The idempotent catalog check ensures both migrations converge to the same final schema regardless of execution order or prior state.
- Perform all DB changes on a volume copy / staging DB before production. Back up `postgres-data` volume before any migration on production.
- The `restart: unless-stopped` → `on-failure:5` change (if adopted) does not touch data.

---

## K. Risks and unresolved questions

1. **PostgreSQL column-specific ON DELETE limitation:** PostgreSQL 17 does **not** support `ON DELETE SET NULL (col)` syntax; `ON DELETE SET NULL` applies to all FK columns. Since `workspace_id` is NOT NULL, `nullOnDelete()` cannot be used. The plan uses `restrictOnDelete()` as the PostgreSQL-safe default. If the business requires SET-NULL-on-delete for `client_preference_id` only, a PostgreSQL trigger or application-level pre-delete cleanup is required. **This decision requires business confirmation before implementation.**
2. **Whether `match_runs`/`property_matches` are recorded in `migrations` on the affected database.** The repeating error indicates they are NOT recorded (failed migrations roll back). Confirm by inspecting `migrations` table on a copy before executing recovery.
3. **Existing rows:** whether any `client_preferences` rows are already referenced by `match_runs`/`property_matches` in production — affects whether `restrictOnDelete()` blocks pending deletes. Read-only check on a copy.
4. **The defensive `on-failure:5` restart policy** is optional; confirm team preference vs keeping `unless-stopped`.
5. **`ProfileRebuildMigrationTest` current state:** not executed — confirm it fails at `match_runs` pre-fix and passes post-fix.
6. **SQLite does not verify PostgreSQL deletion semantics.** RESTRICT behavior is testable on SQLite; any future trigger-based SET NULL requires a real PostgreSQL 17 database.

**Missing information / do not improvise:** none blocking — the repository contains all migrations and the defect is fully explained. If a production DB copy shows a different partial state than assumed, revisit section E before executing recovery.

---

**STOP.** Plan is implementation-ready. Await explicit approval before any implementation.