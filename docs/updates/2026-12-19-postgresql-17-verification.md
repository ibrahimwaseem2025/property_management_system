# PostgreSQL 17 verification — live execution evidence (H1.1 / H1.5)

**Date:** 2026-12-19
**Environment:** portable PostgreSQL **17.5** (unprivileged scratch cluster on
`127.0.0.1:5433`, extension `pg_trgm 1.6`); disposable databases only
(`h4r_test` for the migration run, `h4r_suite` for the test suite). PHP 8.5 /
Laravel 13 / Pest 4. **Never pointed at a production database.**

---

## 1. H1.1 — migration + seed confirmation run

```
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5433 DB_DATABASE=h4r_test \
  php artisan migrate:fresh --seed --force
```

**Result: exit 0.** All migrations ran; all 13 seeders completed
(`Dropping all tables … 99.86ms DONE`; 144 execution steps).

Post-execution catalog verification (`pg_catalog`):

| Check | Result |
|---|---|
| Tables in `public` | 95 |
| Partial unique indexes | **exactly the 8 expected** (`leases_one_live_per_unit`, `rent_schedules_one_live_per_period`, `rental_applications_one_open_per_client_unit`, `client_preferences_one_default_per_client`, `owner_payouts_one_live_per_period`, `management_fees_one_active_per_period`, `payments_external_reference_dedup`, `property_media_one_primary_per_property`) |
| CHECK constraints | 18 (status vocabularies, positive amounts, percentage bounds, XOR party profile) |
| Composite (multi-column) workspace FKs | 40+ (all cross-entity references to anchored parents) |
| Invalid / `NOT VALID` indexes | 0 |
| `pg_trgm` GIN indexes | 9 (equipment ×3, users ×3, workspaces ×2, file_items ×1, equipment_categories ×1) |
| Preference deletion semantics (D-8) | referenced preference delete refused (`workspace_id` NOT NULL inside the composite `ON DELETE SET NULL`); unreferenced rows delete cleanly |

## 2. H1.2 — integrity suites adapted for dual-engine introspection

The five Phase-R9 integrity suites now run **engine-agnostic** assertions via
`tests/Feature/Integrity/CatalogInspection.php` (PRAGMA on SQLite,
`pg_catalog`/`information_schema` on PostgreSQL):

- `AnchorCoverageTest` — anchor coverage, composite-FK shape (with the
  driver-conditional R9-D1 exception list: SQLite keeps the registered
  deviation; PostgreSQL asserts **zero** single-column FKs to anchored
  parents), migration ordering, branch-FK compositeness;
- `OrphanCheckTest` — FK-edge orphan sweep + workspace-drift sweep;
- `PartialUniqueIntegrityTest` — WHERE-clause presence (`sqlite_master` /
  `pg_indexes`) + engine-level duplicate rejection;
- `ForeignKeyActionMatrixTest` — raw-delete RESTRICT/CASCADE/SET NULL matrix,
  with `CatalogInspection::probeViolation()` SAVEPOINT isolation so the
  post-violation existence checks survive PostgreSQL's abort-on-error
  semantics (SQLSTATE 25P02);
- `IndexSanityTest` — hot-path plan assertions (`EXPLAIN QUERY PLAN` /
  `EXPLAIN (FORMAT JSON)`), with `enable_seqscan` disabled for the pgsql
  branch because rows inserted inside the test transaction carry no planner
  statistics (reltuples = 0).

The seven behavioural suites that carried SQLite-only PRAGMA introspection
(`PropertyModelTest`, `ListingAvailabilityTest`, `ListingSearchVisibilityTest`,
`ApplicationLifecycleTest`, `LeasePartialUniqueTest`, `MaintenanceCostTest`,
`MaintenanceLifecycleTest`) were converted to the same helper — equivalent
assertions on both engines, no test skipped on either engine for schema
introspection. Expected-violation blocks across the suites are SAVEPOINT
probes (identical semantics on both engines).

## 3. H1.3 — PostgreSQL search and date-boundary smoke tests

`tests/Feature/Postgres/PostgresSearchAndDatesTest.php` (pgsql-only):

- **ILIKE vs LIKE** — the engine difference every driver-guarded search
  exists for: uppercase pattern matches via `ilike`, never via `like`;
- **pg_trgm behaviour** — a mid-word fragment query matches exactly one row
  and the plan uses the `users_first_name_trgm_idx` / `users_email_trgm_idx`
  GIN indexes (seq scan disabled for determinism);
- **R3-D3 publication window** — a lapsed `expires_at` (native timestamp)
  disappears from the searchable surface and reappears on a future window;
- **native DATE boundaries** — `rent_schedules.due_date` and
  `property_listings.available_from` (`whereDate` exactness on real DATE
  columns).

## 4. H1.4 — composite foreign-key completion

**The catalog recheck found the R9-D1 exception list stale for PostgreSQL:**
of the 17 registered exception edges, 16 were already composite in the
shipped migrations; exactly **one** single-column edge to an anchored parent
remained (`property_registration_history → property_registrations`, CASCADE).
The remaining flagged single-column FKs are the R9-D2 pure-cascade children
without a `workspace_id` column (preference pivots, viewing-feedback reasons)
— excluded by doctrine.

Delivered (driver-guarded, no SQLite impact):

1. `2026_12_19_000001_convert_registration_history_fk_composite_on_pgsql.php`
   — converts the last edge to
   `FOREIGN KEY (workspace_id, registration_id) REFERENCES
   property_registrations (workspace_id, id) ON DELETE CASCADE`, refusing to
   run when live data has drifted off its parent's workspace. **No migration
   was made where none was required** (the 16 already-composite edges and the
   D-8 deletion semantics needed no DDL).
2. `tests/Feature/Integrity/CompositeForeignKeyCatalogTest.php` —
   PostgreSQL: zero single-column FKs to anchored parents; engine-level
   **cross-workspace rejection** on `property_matches → client_preferences`,
   `client_inquiries → client_profiles`, `maintenance_requests → properties`
   (constraint-name-asserted) plus the `lease_parties` drift case;
   **D-8 preference-delete behaviour** verified live on both engines; the
   composite registration-history FK registered with CASCADE; SQLite keeps
   its registered deviation (skipped test documents it).

## 5. H1.5 — full suite on PostgreSQL 17.5

```
php -d memory_limit=2048M vendor/bin/pest -c phpunit.pg.xml   # PostgreSQL 17.5
php -d memory_limit=2048M vendor/bin/pest                     # SQLite (regression)
```

| Engine | Result | Skipped (by design) |
|---|---|---|
| PostgreSQL 17.5 (`h4r_suite`, fresh) | **exit 0 — 1153 passed, 4673 assertions**, 272.59s | 1 — the SQLite-only registered-deviation test |
| SQLite (regression, fresh) | **exit 0 — 1147 passed, 4653 assertions**, 206.81s | 7 — the pgsql-gated H1.3/H1.4 catalog & smoke tests |

Identical discovery on both engines: `pest --list-tests` reports **1154**
tests under each configuration. **Financial cent-level reconciliation**,
integrity suites, tenant-isolation suites and the integrated walkthrough all
ran within the PostgreSQL pass.

### Engine-specific regressions found and fixed by the full PG run (the reason H1.5 exists)

| # | Defect | Fix |
|---|---|---|
| R1 | `rental_applications.status varchar(30)` cannot hold the documented 33-char status `additional_information_required` (also `application_status_history.old/new_status`) — invisible on SQLite, SQLSTATE 22001 on PG | `2026_12_19_000002_widen_rental_application_status_column_on_pgsql.php` (pgsql-only widen to 50) |
| R2 | `ChatController::markRead` queried `data->conversation_id` — the kit `notifications.data` column is TEXT; PG refuses `text ->> unknown` (42883) | driver-guarded query: `data::jsonb->>'conversation_id' = ?` (string binding) on pgsql; Laravel json-path on SQLite |
| R3 | `MonitoringController` ran the `exists` closure for non-integer `user_id` filters — PG refuses `users.id = 'not-a-number'` (22P02) → 500 instead of a validation error | `'bail'` on the `user_id` rule (validation stops before the query) |
| R4 | `augment_client_profiles::down()` / `augment_owner_profiles::down()` re-added the kit CASCADE user FK without dropping the RESTRICT one restored by `finalize_profiles::down()` — replay collision (42710) on PG | `RebuildSchema::dropPgConstraint(...)` guards in both `down()`s (invisible on SQLite's copy-swap) |
| R5 | `ProfileRebuildMigrationTest` rollback wave count stale after the two W1 migrations | wave 59 → 61 (with the wave-math comment updated) |
| R6 | `ProfileBackfillTest` asserted a boolean app setting as int `1` — PG returns `true` | cast to bool, `toBeTrue()` |
| R7 | Expected-violation blocks left the RefreshDatabase transaction aborted (25P02) for subsequent queries | `CatalogInspection::probeViolation()` SAVEPOINT probes across the suites |

## 6. Verification caveat (honest scope, repeated)

The three layers of PostgreSQL compatibility are separately evidenced:

1. **Migration implementation** — shipped at `origin/dev @ a4234f3` (reviewed);
2. **Successful execution** — §1 (this document, live PG 17.5);
3. **Full compatibility testing** — §5 (full Pest suite green on the
   production engine, plus the regression fixes above).

Claims beyond these layers (production sizing, RDS/Docker-specific behaviour)
remain unverified here and are owner-environment concerns.
