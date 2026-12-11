# Geography & Branch Coverage — Phase 01 (Organizational Foundation and Geography)

The job story, the design decisions, the schema, and the deviation register
for the geography layer of the Phase 01 master blueprint
(`HOUSING_4_RAAJJE — Complete Master Relational Database Schema` §3.1–3.4 and
§2.5). Branch integration and staff assignments (blueprint §2.1–2.2) were
implemented in Phase 1 and are reused unchanged — nothing was duplicated.

## Job story

> As a Housing_4_Raajje workspace **admin**
> I want a normalized, authoritative geography of the Maldives (countries,
> atolls, islands, wards) and to record which islands each branch covers
> so that every later phase can ask *"where exactly is this property, and
> which branch is responsible for it?"* — without hardcoding geography into
> the application.

## Preflight decisions

| Question | Decision |
| --- | --- |
| Domain placement | New `App\Domains\Geography\Models\{Country,Atoll,Island,LocalArea}` — global reference data, its own domain. `BranchServiceArea` lives in `App\Domains\Branches\Models` because it is branch-module configuration, not reference data. |
| Workspace scoping | **None on geography.** Countries/atolls/islands/local_areas carry no `workspace_id`: every workspace shares one authoritative Maldives geography (blueprint §3 defines no workspace column). Workspace safety lives on `branch_service_areas`. |
| Workspace safety of coverage | DATABASE-level: composite FK `(workspace_id, branch_id) → branches(workspace_id, id)` built on the new `unique(workspace_id, id)` anchor on `branches` (blueprint §1.2 "unique anchor when needed for composite foreign keys"). A coverage row pointing at another workspace's branch is physically impossible. |
| Branch model deltas | Blueprint §2.1 lists `code/phone/email`; the adopted Phase 1 schema deliberately ships `name/slug/address/is_active/manager_id`. **Not added** — nothing in this phase consumes them, and the adopted branches.md documents the lean schema. Registered below for the owner to approve when property registration needs branch codes. |
| `branch_user` deltas | Blueprint §2.2 lists `workspace_id/is_primary/assigned_at/ended_at`. The adopted pivot (composite PK `branch_id+user_id` + timestamps) is reused unchanged; per (branch, user) there is exactly one active assignment, which the composite PK already guarantees. Registered below. |
| Attach/detach authorization | Same access model as staff assignments: view = any workspace member; manage = `manage branches` (workspace Admin + Editor; super-admin bypass via `Gate::before`). Endpoints gated `module:branch`. |
| Inactive islands | An island can be retired (`is_active = false`); retired islands cannot be newly attached (validation `is_active = true`) but stay valid history. |
| Activity log | `BranchServiceArea` logs create/update/delete to log name `branch_service_area` (attach/detach are audited like staff assignments). Geography reference rows are NOT activity-logged — seeding 60+ rows would pollute the audit trail; there is no CRUD surface to audit. |
| Live updates | No `BroadcastsResourceChanges` — coverage has no UI surface in this phase (backend/DB layer for later phases). Add broadcasting together with the UI that consumes it. |
| Frontend | None in this phase — the phase deliverables are migrations/models/relationships/seeders/authorization/tests/docs. Coverage endpoints are JSON/redirect-ready for the later property-registration phase. |
| Dhivehi names | `name_dv` and `island_code` are seeded **NULL** — Dhivehi spellings are not invented; populate from an authoritative source when provided. |

## Schema

### `countries` — blueprint §3.1 (global)

| Column | Type | Notes |
| --- | --- | --- |
| id | bigint PK | |
| iso_code | char(2) | ISO 3166-1 alpha-2; **unique** business key |
| iso3_code | char(3) NULL | alpha-3, optional |
| name | string(100) | English short name |

### `atolls` — blueprint §3.2 (global)

| Column | Type | Notes |
| --- | --- | --- |
| id | bigint PK | |
| name | string(100) | e.g. `Kaafu` |
| name_dv | string(150) NULL | NULL — never invented |
| code | string(20) NULL | canonical abbreviation (`HA`, `HD`, `K`, …) |

### `islands` — blueprint §3.3 (global)

| Column | Type | Notes |
| --- | --- | --- |
| id | bigint PK | |
| atoll_id | bigint FK → `atolls` | `cascadeOnDelete`; NOT NULL — an island always belongs to an atoll |
| name | string(120) | unique **within the atoll** (`unique(atoll_id, name)`); the same name may exist in two atolls |
| name_dv | string(150) NULL | NULL — never invented |
| island_code | string(30) NULL | NULL — never invented |
| is_active | boolean | default `true`; retired reference rows stay queryable |

Indexes: `unique(atoll_id, name)`, `index(atoll_id, is_active)`.

### `local_areas` — blueprint §3.4 (global)

| Column | Type | Notes |
| --- | --- | --- |
| id | bigint PK | |
| island_id | bigint FK → `islands` | `cascadeOnDelete` |
| name | string(120) | unique **within the island** (`unique(island_id, name)`) |
| name_dv | string(150) NULL | NULL — never invented |
| is_active | boolean | default `true` |

### `branch_service_areas` — blueprint §2.5 (workspace-owned)

| Column | Type | Notes |
| --- | --- | --- |
| id | bigint PK | |
| workspace_id | bigint FK → `workspaces` | `cascadeOnDelete` |
| branch_id | bigint | no plain FK — covered by the composite FK below |
| island_id | bigint FK → `islands` | `cascadeOnDelete` |
| timestamps | | attach moment |

Constraints:
- **Composite FK** `(workspace_id, branch_id) → branches(workspace_id, id)`
  `cascadeOnDelete` — the workspace-safety invariant (needs the branch
  anchor `unique(workspace_id, id)`, added in this phase).
- `unique(workspace_id, branch_id, island_id)` — one row per island per
  branch; the same island may be covered by several branches.
- `index(island_id)` — reverse lookups ("which branches cover this island?")
  for later phases' branch recommendation.

## Routes (`module:branch` gated)

| Verb | Path | Name | Access |
| --- | --- | --- | --- |
| GET | `/branches/{branch}/service-areas` | `branches.service-areas.index` | JSON list (island + atoll names); any member |
| POST | `/branches/{branch}/service-areas` | `branches.service-areas.store` | attach `island_id`; `manage branches` |
| DELETE | `/branches/{branch}/service-areas/{island}` | `branches.service-areas.destroy` | detach; `manage branches` |

All workspace-scoped; a branch from another workspace 404s (`assertBelongs`),
a member without `manage branches` gets 403 on attach/detach.

## Seeding

- `GeographySeeder` — 60 curated countries (Maldives + the South-Asian labour
  corridor + common visitor/expatriate markets; extendable, not the full ISO
  catalogue), the 19 administrative atolls, the three operational islands
  (Malé, Hulhumalé, Villingili under Kaafu) and six documented sub-areas
  (Malé's four wards: Henveiru, Galolhu, Maafannu, Macchangolhi; Hulhumalé's
  two development phases). Idempotent (`firstOrCreate` on natural keys).
- `BranchServiceAreaSeeder` — each branch covers the island it sits on
  (`male → Malé`, `hulhumale → Hulhumalé`, `villingili → Villingili`),
  matched by branch slug / island name, tolerant of missing rows like
  `BranchSeeder`.
- Wired into `DatabaseSeeder` in dependency order: `GeographySeeder` before
  `BranchSeeder`, `BranchServiceAreaSeeder` after.

## Blueprint deviation register (for owner review)

| Blueprint item | Adopted design | Why / needed decision |
| --- | --- | --- |
| §2.1 `branches.code/phone/email` | not implemented (Phase 1 lean schema kept) | No consumer in this phase; `code` becomes relevant for reference numbers in property registration. Decide before that phase. |
| §2.2 `branch_user.workspace_id/is_primary/assigned_at/ended_at` | pivot kept as Phase 1 built it (composite PK + timestamps) | One row per (branch, user) — the composite PK already guarantees uniqueness; assignment history and "primary branch" have no consumer yet. |
| §3 geography `name_dv`, `island_code` | seeded NULL | Needs an authoritative Dhivehi / official source; never invented. |
| §3 countries | curated starter set (60), not full ISO 3166 | Extendable reference data; full catalogue can be loaded when needed. |
| §2.4 `branch_operating_hours` | not implemented | Not among the five Phase 01 requirements (branch integration, staff assignments, geography, coverage, workspace-safe constraints). No consumer exists. |

## Tests

`tests/Feature/Geography/GeographyReferenceTest.php` (hierarchy relations,
`unique(atoll_id,name)` / `unique(island_id,name)` / ISO uniqueness, NOT NULL
atoll FK, `active` scopes) · `tests/Feature/Geography/GeographySeederTest.php`
(seed contents, 19 atolls + canonical codes, idempotency, no invented Dhivehi)
· `tests/Feature/Branch/BranchServiceAreaTest.php` (auth, permission, JSON
index, attach/detach, validation, duplicate coverage, cross-workspace 404,
**DB-level composite-FK workspace safety**, cascades, activity log) ·
`tests/Feature/Branch/BranchServiceAreaSeederTest.php` (coverage mapping,
idempotency, tolerance).
