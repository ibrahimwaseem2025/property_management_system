# listings.md — Listings and availability (Phase R3, HOUSING_4_RAAJJE)

**Status:** implemented (branch `phase04-r3-listings`, test-first checkpoint `294bce4`, implementation `08c6670`)
**Implements:** FINAL-INTEGRATED-SCHEMA §2.4.1–2.4.2 (listings + history), §7.1 #4 (published + available search), §7.2 (the three-state rule), roadmap §R3 (availability write-path lockdown)
**Companion:** `PHASE-LOG.md` (evidence + deviations) · `FINAL-INTEGRATED-SCHEMA.md` §2.4 (approved design)

---

## 1. What this phase built

R3 is the offer layer over the R2 property foundation: the client-visible advertisement of a unit, its publication lifecycle and the portal search surface — deliberately separate from the property record, the unit's condition and the actual occupancy.

| Table | Disposition | Purpose |
|---|---|---|
| `property_listings` | NEW (W+B, anchor) | One offer per unit; publication axis + availability axis + offer economics |
| `listing_status_history` | NEW (W) | Append-only walk of both axes (publication now; availability writers land in R4/R6) |

No staff UI ships in R3 (the roadmap's schema-first policy): the lifecycle is exercised by the tests and the demo seeder; the list/detail/portal surfaces belong to the later dashboard phase.

## 2. Job story

> When a managed unit is ready for the market, the system must let an authorised specialist draft an offer for exactly one unit, put it live only while the property is active, the ownership is current, the unit is in working order and the owner is active — keep every state change in an append-only history — and surface it to clients only while it is published, available and unexpired, with `rented`/`available` reachable exclusively by the lease service.

## 3. Data dictionary §6 (the listings tables)

### 3.1 `property_listings`
`id` PK · `workspace_id` FK→workspaces CASCADE · `property_id` unsigned bigint — **composite FK (workspace_id, property_id) → properties RESTRICT** · `property_unit_id` unsigned bigint — **composite FK (workspace_id, property_unit_id) → property_units RESTRICT** (one listing per unit — app rule) · `owner_profile_id` unsigned bigint — **composite FK (workspace_id, owner_profile_id) → owner_profiles RESTRICT** (current owner at listing time) · `branch_id` unsigned bigint — **composite FK (workspace_id, branch_id) → branches RESTRICT** (= the property's branch) · `listing_reference` varchar(50) — `UNIQUE(workspace_id, listing_reference)`, allocated from the `listing` workspace sequence (`LST-ML-00001` style) · `title` varchar(180) · `description` text NULL · `monthly_rent` decimal(12,2) NOT NULL (> 0 — future FormRequest rule) · `currency_code` char(3) default `MVR` · `minimum_lease_months`/`maximum_lease_months` smallint NULL (bounds — FormRequest rule) · `availability_status` varchar(30) NOT NULL default `available` — enum(`available|reserved|rented|under_maintenance|unavailable`) · `publication_status` varchar(30) NOT NULL default `draft` — enum(`draft|pending_approval|published|suspended|withdrawn|expired`) · `available_from` date NULL · `published_at` timestamp NULL · `expires_at` timestamp NULL (expiry is a scheduled transition) · `created_by_user_id` FK→users RESTRICT · `approved_by_user_id` FK→users SET NULL · timestamps. **No soft delete** — withdrawal/expiry are the terminal states and history keeps the walk.

**Keys:** anchor `UNIQUE(workspace_id, id)`; `UNIQUE(workspace_id, listing_reference)`. **Indexes:** (workspace_id, publication_status, availability_status) — the search scan; (workspace_id, monthly_rent); (workspace_id, branch_id); (workspace_id, property_unit_id).

**Invariants:** publishable only when the property is approved (`operational_status = active` — existence = approval, R2), the ownership for the listing's owner is CURRENT (`valid_from ≤ today` AND (`valid_until` NULL or `≥ today`)), the unit's `operational_status = active` and the owner profile is `active` (none soft-deleted). An active lease forces `availability_status = rented` and suppresses the listing from search (R6). Expiry is a scheduled transition — but a lapsed `expires_at` is unsearchable even before the scheduler runs (R3-D3).

### 3.2 `listing_status_history`
`id` PK · `workspace_id` FK→workspaces CASCADE · `listing_id` unsigned bigint — **composite FK (workspace_id, listing_id) → property_listings CASCADE** (R3-D7) · `old_status` varchar(30) NULL · `new_status` varchar(30) NOT NULL · `changed_by_user_id` FK→users SET NULL (NULL = scheduled system transition) · `reason` text NULL · `created_at` (append-only; no updates — `UPDATED_AT = null`). **Keys:** anchor `UNIQUE(workspace_id, id)`. **Index:** (workspace_id, listing_id, created_at). Written exclusively by `ListingLifecycle` (and the R4/R6 availability writers); rows cascade with their listing.

## 4. The two axes and the three-state rule (§7.2 as implemented)

```mermaid
stateDiagram-v2
    direction LR
    state "publication axis" as pub {
        [*] --> draft
        draft --> pending_approval: future owner portal flow (R3-D5, no writer yet)
        draft --> published: staff publish (gate checked)
        pending_approval --> published: staff publish (gate checked)
        published --> suspended: staff suspend (reason required)
        suspended --> published: staff re-publish (gate re-checked)
        published --> expired: scheduled expire (no actor)
        suspended --> expired: scheduled expire
        expired --> published: staff re-publish (gate re-checked)
        draft --> withdrawn: withdraw (reason required)
        pending_approval --> withdrawn: withdraw
        published --> withdrawn: withdraw
        suspended --> withdrawn: withdraw
        expired --> withdrawn: withdraw
        withdrawn --> [*]
    }
```

The availability axis (`available → reserved → rented`) is **not a state machine in R3**: its writers live in later phases by design — `reserved` is stamped by the R4 application service (application review approval), `rented`/`available` ONLY by the R6 lease service (activation/termination). The enforcement is structural, not conventional:

1. neither `publication_status` nor `availability_status` is mass-assignable (excluded from `$fillable` — a controller-style `create()`/`update()` silently keeps the defaults, proven by test);
2. `ListingLifecycle` exposes NO availability setter (reflection-swept in the test suite);
3. the only dataset path is the demo seeder's `forceFill` + documented history row (R3-D6).

Three axes that must never be conflated: unit `operational_status` = physical condition (staff-managed, R2); listing `availability_status` = the offer state; occupancy = derived from the active lease (R6), stored nowhere.

## 5. The publish gate

`ListingLifecycle::assertPublishable` (runs inside the publish transaction, on EVERY publication round — original publish, re-publish from suspended/expired):

| Condition | Check | Refusal message covers |
|---|---|---|
| Property approved & active | `operational_status = active`, not soft-deleted (withTrashed lookup) | retired / maintenance / erased assets host no new offer |
| Unit in working order | `operational_status = active`, not soft-deleted | a retired/unmaintained unit cannot be let |
| Ownership current | `(workspace, property, owner)` row with `valid_from ≤ end-of-today` AND (`valid_until` NULL or `≥ start-of-today`) | ownership transferred/closed → no live offer |
| Owner active | profile `status = active`, not soft-deleted | suspended/pending/erased owners' offers stay dark |

Day bounds are compared as DATETIME strings (Laravel stores date-cast columns as `Y-m-d H:i:s` on SQLite; DATE on PostgreSQL) — a bare date string fails lexicographically on SQLite.

## 6. Reference allocation

`ListingLifecycle::allocateReference(workspace, branch)` → `ReferenceAllocator` over the workspace's `listing` sequence → `LST-` + branch segment (`male→ML`, `hulhumale→HM`, `villingili→VL`, from `config/properties.php` — one branch vocabulary across the domain) + zero-padded counter. The branch segment differs, the workspace-wide counter does not: `LST-ML-00001`, then `LST-HM-00002` — mirroring the property codes (`H4R-ML-00001`, `H4R-HM-00002`). Prefix configured in `config/listings.php`.

## 7. Search surface

`PropertyListing::scopeSearchable` = `publication_status = published` AND `availability_status = available` AND (`expires_at` NULL or in the future). It rides `BelongsToWorkspace` (the global scope filters to the active workspace); branch filtering is an explicit, workspace-safe query — **no automatic branch-level visibility** (UD-01 stays gated, workspace-scoped only). The status-pair index backs the scan.

## 8. Authorization model

| Surface | Owner (self-service) | Receptionist | Staff | Branch Manager | Admin |
|---|---|---|---|---|---|
| Staff listing detail | — | `view listings` | `view listings` | `view listings` | all |
| Create/edit listing details | — | — | `manage listings` | `manage listings` | all |
| Publish / suspend / expire | — | — | — (manager-level) | `publish listings` | all |
| Read own offer | `viewOwn` via profile ownership (no permission) | — | — | — | — |
| Availability writes (`reserved`/`rented`/`available`) | nobody in R3 — R4 (reserved), R6 (lease service) own them | | | | |

Module `listings` (morph alias `property_listing`, files capability OFF — the gallery stays with the property; log ON). Permissions seeded per the matrix; `ListingPolicy` registered via `Gate::policy` with the workspace assertBelongs backstop (foreign rows denied, never leaked).

## 9. Seeded dataset (ListingDemoSeeder)

- **LST-ML-00001** — published + available: Reef View Flat (`H4R-ML-00001`) unit A-1, the Malé 2BR, 12,500.00 MVR — driven through the REAL publication walk (manager actor)
- **LST-HM-00002** — published + **reserved**: Lotus Court (`H4R-HM-00002`) unit A-1, 15,000.00 MVR — published, then stamped `reserved` with a documented history row (the R4 ApplicationLifecycle owns the real path; R3-D6)

Idempotent (per-unit natural key + status-driven advance), prerequisite-guarded, sequence counter aligned. `searchable()` returns exactly one row.

## 10. Blueprint deviation register (for owner review)

See `PHASE-LOG.md` §7 — R3-D1 (UD-01 fallback), R3-D2 (no staff UI in R3), R3-D3 (lapsed expires_at unsearchable before the scheduler), R3-D4 (withdraw terminal), R3-D5 (pending_approval vocabulary-complete, no writer yet), R3-D6 (seeder reservation stamp), R3-D7 (history child FK + anchor strengthened), plus the carried R1/R2 registers. Media for listings rides `property_media`/`file_items` (no `listing media` table — per the approved reconciliation).
