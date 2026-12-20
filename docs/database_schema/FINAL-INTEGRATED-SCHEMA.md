# HOUSING_4_RAAJJE — Phase 02 · Deliverable 2 of 3
# Final Integrated Database Schema

**File:** `phase-02-schema/FINAL-INTEGRATED-SCHEMA.md`
**Status:** DESIGN DELIVERABLE — complete target schema for the approved business scope. No repository change is authorised by this document.
**Date:** 2026-12-11
**Companion documents:** `SCHEMA-RECONCILIATION.md` (why each entity exists / does not). Build order and execution record: the phase logs (`docs/phases/*/PHASE-LOG.md`) — the former roadmap file was removed (see `docs/decisions/DECISIONS.md` D-3).

---

## 1. Conventions

These conventions bind every table below. They are the *implemented* conventions of this repository (verified: kit tables, Phase 1–2 migrations, geography migrations), extended only where the blueprint §1.2 requires it.

| Rule | Convention |
|---|---|
| Primary keys | `id` unsigned BIGINT auto-increment (`$table->id()`), except pure pivots (composite PK) |
| Tenancy | Every workspace-owned table: `workspace_id` BIGINT NOT NULL, FK → `workspaces` **CASCADE**, model uses `BelongsToWorkspace` (global scope + auto-stamp). Reference tables (geography, property types, feedback categories) carry **no** `workspace_id` by design |
| Workspace-safety anchors | Any workspace-owned table referenced by another workspace-owned table carries `UNIQUE(workspace_id, id)` (the "anchor", blueprint §1.2). Children then reference parents with **composite FKs** `(workspace_id, parent_id) → parent(workspace_id, id)`, making cross-workspace references physically impossible (pattern proven by `branch_service_areas`). The rule applies uniformly — including run/match, viewing/feedback, document/signature and ledger/line-item children; per-table spec rows mark composite columns with 🔒 |
| Branch references | `branch_id` columns use the same composite FK onto `branches(workspace_id, id)`. Branch-owned entities: NOT NULL; entities that derive the branch later (registrations): NULL with an application rule |
| Money | `DECIMAL(12,2)`, never float; `currency_code CHAR(3)` NOT NULL DEFAULT `'MVR'` on every monetary table |
| Enumerations | `VARCHAR(n)` + PHP backed enums validated in FormRequests/services (kit convention; portable across SQLite/PostgreSQL). DB CHECK constraints only where both engines support them and the rule is structural (dates, positivity) |
| Timestamps | `created_at`/`updated_at` nullable on all tables (Laravel default). Append-only tables carry `created_at` only |
| Soft deletes | Only where the entity's history must survive UI deletion: profiles, properties, units. Financial/contractual rows are never deleted at all (void/reverse instead) |
| Actors | Columns evidencing an action (`created_by`, `recorded_by`, `executing_staff_user_id`, `signer_user_id`, `verified_by` where it evidences verification…) → FK **RESTRICT** (users are banned/anonymised, never hard-deleted). Columns expressing a *current assignment* (`assigned_to`, `managed_by`, `manager_id`, `reviewed_by`) → **SET NULL** |
| Naming | Existing repo conventions: snake_case, `*_id` FKs, `*_at` timestamps, `*_on` dates, reference columns named `*_reference` / `*_code`, pivot tables named `a_b` |
| Sequences | Human references are allocated from `workspace_sequences` (race-free) and enforced `UNIQUE(workspace_id, …)` |
| Status history | Every managed lifecycle entity has an `*_status_history` child table recording `old_status → new_status`, actor, reason |

---

## 2. Table specifications

Legend: **W** = workspace-scoped · **B** = branch column · **anchor** = `UNIQUE(workspace_id, id)` present · 🔒 = composite (workspace-safe) FK.

### 2.1 Infrastructure and global reference data

#### 2.1.1 `workspace_sequences` — NEW (W)
Race-free allocation of per-workspace human references (property codes, lease, application, payment, payout references).

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE |
| sequence_type | varchar(40) | NO | | `property`, `listing`, `inquiry`, `application`, `viewing`, `lease`, `payment`, `deposit`, `payout` |
| prefix | varchar(20) | YES | | e.g. `H4R-ML-` |
| current_value | bigint | NO | 0 | monotonic counter |
| reset_period | varchar(20) | YES | | reserved (yearly reset if ever required) |
| created_at / updated_at | timestamp | YES | | |

Keys: `UNIQUE(workspace_id, sequence_type)`.
Invariants: allocation = single transaction: `UPDATE … SET current_value = current_value + 1 … RETURNING` (pg) / equivalent locked read-update (SQLite); never decremented; gaps acceptable.

#### 2.1.2 `property_types` — NEW (global)
| Column | Type | Null | Notes |
|---|---|---|---|
| id | bigint | NO | PK |
| code | varchar(40) | NO | UNIQUE — `apartment`, `flat`, `house`, `commercial_unit` (seed) |
| name | varchar(100) | NO | |
| description | text | YES | |
| is_active | boolean | NO | default true |
| created_at / updated_at | timestamp | YES | |

#### 2.1.3 `viewing_feedback_categories` — NEW (global)
| Column | Type | Null | Notes |
|---|---|---|---|
| id | bigint | NO | PK |
| code | varchar(40) | NO | UNIQUE — seed: `PRICE_HIGH`, `LOCATION_FAR`, `ROOM_SIZE`, `CONDITION`, `FURNISHING`, `OTHER` (+ positive codes from docs: `INTERESTED`…) |
| name | varchar(120) | NO | chart label |
| category | varchar(15) | NO | `pricing` \| `location` \| `condition` \| `size` \| `other` \| `positive` (chart grouping) |
| description | text | YES | |
| display_order | smallint | NO | default 0 |
| is_active | boolean | NO | default true |
| created_at / updated_at | timestamp | YES | |

### 2.2 Identity and external profiles

#### 2.2.1 `identity_registry` — NEW (W, anchor) — implements AD-05
Canonical identity-document record per workspace. Owner and client profiles **reference** it; the same person who is both Owner and Client legitimately references the *same* row; two independent rows for the same document are impossible.

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE |
| document_type | varchar(20) | NO | `national_id` | `national_id` \| `passport` |
| id_number_encrypted | text | NO | | Laravel `encrypted` cast, **dedicated key** (`IDENTITY_ENCRYPTION_KEY`) |
| id_hash | char(64) | NO | | HMAC-SHA256 hex, pepper = `IDENTITY_BLIND_INDEX_KEY` (separate key); input = `document_type + "\n" + normalised number` |
| issuing_country_id | bigint | YES | | FK → countries (Phase 01 geography) |
| issued_at | date | YES | | |
| expires_at | date | YES | | |
| created_by_user_id | bigint | YES | | FK → users SET NULL |
| created_at / updated_at | timestamp | YES | | |

Keys: `UNIQUE(workspace_id, document_type, id_hash)` (anti-duplicate invariant, BR-16) · **anchor** `UNIQUE(workspace_id, id)`.
Invariants: plaintext never stored; hash never exposed (excluded from serialization/search/logs); rows created only by the identity service (normalise → HMAC → transactional find-or-create with unique-violation retry); no soft delete (erasure is the controlled AD-07 workflow).

#### 2.2.2 `owner_profiles` — REBUILT (W, anchor) — implements AD-03/05/07
Current Phase 2 shape (global, plaintext ID, CASCADE user FK) is replaced. Full rebuild migration set: Deliverable 2 §13 / precursor M4–M8.

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE (backfilled M6) |
| user_id | bigint | NO | | FK → users **RESTRICT** (was CASCADE) |
| branch_id | bigint | YES | | 🔒 composite → branches(workspace_id, id) RESTRICT — registering/home branch; required at verification (R5 rule) |
| identity_registry_id | bigint | YES | | 🔒 composite → identity_registry(workspace_id, id) RESTRICT · **UNIQUE(identity_registry_id)** (max one owner profile per identity) |
| status | varchar(15) | NO | `pending` | `pending` \| `active` \| `suspended` |
| phone | varchar(30) | YES | | |
| alt_phone | varchar(30) | YES | | |
| address | varchar(255) | YES | | |
| island | varchar(120) | YES | | legacy contact text, retained |
| phone_verified_at | timestamp | YES | | BR-14 gate for property submission |
| verified_by_user_id | bigint | YES | | FK → users SET NULL |
| verified_at | timestamp | YES | | |
| payout_method | varchar(20) | NO | `bank_transfer` | `bank_transfer` \| `cash` |
| bank_name | varchar(120) | YES | | |
| bank_account_holder | varchar(120) | YES | | |
| bank_account_number | text | YES | | **encrypted cast**, no blind index (AD-02 minimalism) |
| payout_notes | text | YES | | **encrypted cast** (free text may embed account details) |
| deleted_at | timestamp | YES | | soft delete (AD-07) |
| created_at / updated_at | timestamp | YES | | |

**Dropped after verified backfill:** `id_type`, `id_number` (global unique — replaced by the registry), `id_expiry_date` (→ `identity_registry.expires_at`).
Keys: `UNIQUE(workspace_id, user_id)` · **anchor** · `UNIQUE(identity_registry_id)`.
Indexes: `(workspace_id, status)`, `(workspace_id, branch_id)`, `island`.
Invariants: no global uniqueness on `user_id`; soft-deleted profiles cannot start submissions; a user may hold an Owner profile in several workspaces (AD-03 semantics).

#### 2.2.3 `client_profiles` — REBUILT (W, anchor) — implements AD-03/05/07
| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE (backfilled M6) |
| user_id | bigint | NO | | FK → users **RESTRICT** |
| branch_id | bigint | YES | | 🔒 composite → branches RESTRICT |
| identity_registry_id | bigint | YES | | 🔒 composite → identity_registry RESTRICT · **UNIQUE(identity_registry_id)** (max one client profile per identity) |
| managed_by_user_id | bigint | YES | | FK → users SET NULL — staff relationship owner (AR-33) |
| status | varchar(15) | NO | `pending` | `pending` \| `active` \| `inactive` \| `blocked` |
| phone / alt_phone | varchar(30) | YES | | |
| date_of_birth | date | YES | | non-indexed, non-searchable (BR-15) |
| nationality | varchar(80) | YES | | transitional string |
| nationality_country_id | bigint | YES | | FK → countries (geography integration; backfill best-effort) |
| household_size | smallint | YES | | |
| preferred_islands | text | YES | | **transitional** free text — parsed into the preference pivots, then dropped (R1 M-set) |
| min_bedrooms / max_bedrooms | smallint | YES | | legacy display snapshot once preferences exist |
| furnished | varchar(20) | NO | `any` | legacy snapshot |
| max_rent_budget | decimal(12,2) | YES | | legacy snapshot |
| currency | char(3) | NO | `MVR` | |
| notes | text | YES | | |
| phone_verified_at | timestamp | YES | | |
| verified_by_user_id | bigint | YES | | FK → users SET NULL |
| verified_at | timestamp | YES | | |
| deleted_at | timestamp | YES | | |
| created_at / updated_at | timestamp | YES | | |

Keys: `UNIQUE(workspace_id, user_id)` · **anchor** · `UNIQUE(identity_registry_id)`. Indexes: `(workspace_id, status)`, `(workspace_id, branch_id)`.
Not added: `sex` (U1 — withheld; additive later if the business supplies a use).

#### 2.2.4 `client_preferences` — NEW (W, anchor)
Structured search preferences — the **only** input the matching engine reads. One `is_default` row per client (backfilled from profile columns), plus optional named saved searches.

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE |
| client_profile_id | bigint | NO | | 🔒 composite → client_profiles RESTRICT |
| preference_name | varchar(120) | YES | | NULL for the default row |
| min_bedrooms / max_bedrooms | smallint | YES | | |
| min_budget / max_budget | decimal(12,2) | YES | | |
| currency | char(3) | NO | `MVR` | |
| furnished_preference | varchar(20) | YES | | `any` \| `furnished` \| `unfurnished` |
| preferred_lease_months | smallint | YES | | |
| is_default | boolean | NO | false | |
| created_at / updated_at | timestamp | YES | | |

Keys: partial `UNIQUE(client_profile_id) WHERE is_default` (dual-engine pattern + service check) · **anchor** `UNIQUE(workspace_id, id)` · INDEX `(workspace_id, client_profile_id)`.
Invariants: matching/BR-15 — criteria never include `sex`/`date_of_birth` (static-analysis + fixture test).

#### 2.2.5 `client_preferred_islands` — NEW (pivot; delivers approved `client_preferred_locations` part 1)
| Column | Type | Notes |
|---|---|---|
| client_profile_id | bigint | PK part; FK → client_profiles **CASCADE** |
| island_id | bigint | PK part; FK → islands **CASCADE** (Phase 01 geography) |
| created_at | timestamp | nullable |

Keys: PK `(client_profile_id, island_id)` · INDEX `island_id` (reverse lookup for matching).

#### 2.2.6 `client_preferred_local_areas` — NEW (pivot; part 2)
Identical shape with `local_area_id` → `local_areas` CASCADE; PK `(client_profile_id, local_area_id)`; INDEX `local_area_id`.

#### 2.2.7 `client_preferred_property_types` — NEW (pivot; supporting)
Identical shape with `property_type_id` → `property_types` CASCADE; PK `(client_profile_id, property_type_id)`; INDEX `property_type_id`.

### 2.3 Property management

#### 2.3.1 `properties` — NEW (W+B, anchor, soft delete)
Approved physical record. **No owner column** — ownership history lives in `property_ownerships`.

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE |
| property_code | varchar(40) | NO | | `UNIQUE(workspace_id, property_code)`; allocated from `workspace_sequences` (`H4R-ML-00012` style) |
| property_type_id | bigint | NO | | FK → property_types RESTRICT |
| name | varchar(180) | NO | | |
| description | text | YES | | |
| island_id | bigint | NO | | FK → islands RESTRICT (Phase 01 geography) |
| local_area_id | bigint | YES | | FK → local_areas RESTRICT |
| house_name / plot_name / goalhi | varchar(150) | YES | | Maldivian address components |
| address_line | text | YES | | |
| latitude / longitude | decimal(10,7) | YES | | |
| year_built | smallint | YES | | |
| total_floors | smallint | YES | | |
| operational_status | varchar(30) | NO | `active` | `active` \| `inactive` \| `under_maintenance` \| `retired` |
| branch_id | bigint | NO | | 🔒 composite → branches RESTRICT — derived from `branch_service_areas` at approval, staff-adjustable (BR-20) |
| created_by_user_id | bigint | NO | | FK → users RESTRICT |
| updated_by_user_id | bigint | YES | | FK → users SET NULL |
| deleted_at | timestamp | YES | | |
| created_at / updated_at | timestamp | YES | | |

Keys: `UNIQUE(workspace_id, property_code)` · **anchor**.
Indexes: `(workspace_id, island_id)`, `(workspace_id, operational_status)`, `(workspace_id, branch_id)`.
Invariants: created only from an approved registration (or seeded); RESTRICT deletion once referenced by units/ownership/leases (history rule §10).

#### 2.3.2 `property_units` — NEW (W+B, anchor, soft delete)
| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE |
| property_id | bigint | NO | | 🔒 composite → properties RESTRICT |
| unit_code | varchar(50) | NO | | `UNIQUE(workspace_id, property_id, unit_code)` (e.g. `A-1`, `GF`) |
| floor_number | smallint | YES | | |
| bedrooms | smallint | NO | | unsigned |
| bathrooms | decimal(3,1) | YES | | |
| area_sqm | decimal(10,2) | YES | | |
| furnished_status | varchar(20) | NO | | `unfurnished` \| `semi_furnished` \| `furnished` |
| operational_status | varchar(30) | NO | `active` | unit **condition**: `active` \| `under_maintenance` \| `unavailable` \| `retired` |
| deleted_at | timestamp | YES | | |
| created_at / updated_at | timestamp | YES | | |

Indexes: `(workspace_id, operational_status)`, `(workspace_id, bedrooms)`, `property_id` (covered by composite FK index).
Invariants: occupancy is **derived** from the active lease, never stored; unit condition ≠ listing availability ≠ occupancy (three distinct states, §7.2); a standalone apartment = one property with exactly one unit.

#### 2.3.3 `property_registrations` — NEW (W, anchor)
The owner's Apartment Registration Form — a submission, never directly a rentable record.

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE |
| owner_profile_id | bigint | NO | | 🔒 composite → owner_profiles RESTRICT — submitter |
| branch_id | bigint | YES | | 🔒 composite → branches RESTRICT — derived at submission from coverage (BR-20); staff-adjustable |
| assigned_to_user_id | bigint | YES | | FK → users SET NULL — reviewing specialist |
| property_type_id | bigint | NO | | FK → property_types RESTRICT |
| proposed_name | varchar(180) | YES | | |
| house_name / plot_name / goalhi | varchar(150) | YES | | |
| island_id | bigint | NO | | FK → islands RESTRICT |
| local_area_id | bigint | YES | | FK → local_areas RESTRICT |
| address_details | text | YES | | |
| room_count | smallint | NO | | > 0 (app rule) |
| bathroom_count | decimal(3,1) | YES | | |
| furnished_status | varchar(20) | NO | | |
| target_monthly_rent | decimal(12,2) | NO | | ≥ 0 |
| currency_code | char(3) | NO | `MVR` | |
| owner_verified_phone | varchar(30) | YES | | phone captured on the form |
| status | varchar(30) | NO | `draft` | `draft` \| `submitted` \| `under_review` \| `changes_requested` \| `approved` \| `rejected` \| `withdrawn` |
| submitted_at | timestamp | YES | | |
| reviewed_by_user_id | bigint | YES | | FK → users SET NULL |
| reviewed_at | timestamp | YES | | |
| rejection_reason | text | YES | | |
| approved_property_id | bigint | YES | | FK → properties SET NULL · **UNIQUE(approved_property_id)** — one conversion per registration, blocks duplicate conversion |
| created_at / updated_at | timestamp | YES | | |

Keys: **anchor** · `UNIQUE(approved_property_id)`.
Indexes: `(workspace_id, status, submitted_at)`, `(workspace_id, assigned_to_user_id)`.
Invariants: submission requires owner profile `active` + `phone_verified_at` set (BR-14) and not soft-deleted (AD-07); approval is transactional (registration status + property + unit + ownership row).

#### 2.3.4 `property_registration_history` — NEW (W)
| Column | Type | Null | Notes |
|---|---|---|---|
| id | bigint | NO | PK |
| workspace_id | bigint | NO | FK → workspaces CASCADE |
| registration_id | bigint | NO | FK → property_registrations CASCADE |
| old_status | varchar(30) | YES | |
| new_status | varchar(30) | NO | |
| changed_by_user_id | bigint | YES | FK → users SET NULL |
| remarks | text | YES | |
| created_at | timestamp | YES | |

#### 2.3.5 `property_ownerships` — NEW (W)
Authoritative ownership record and history; multi-owner capable.

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE |
| property_id | bigint | NO | | 🔒 composite → properties RESTRICT |
| owner_profile_id | bigint | NO | | 🔒 composite → owner_profiles RESTRICT |
| ownership_percentage | decimal(5,2) | YES | | > 0 and ≤ 100 when supplied |
| valid_from | date | NO | | |
| valid_until | date | YES | | NULL = current ownership |
| ownership_reference | varchar(100) | YES | | deed/registrar reference |
| verification_status | varchar(30) | NO | `unverified` | `unverified` \| `verified` \| `rejected` |
| recorded_by_user_id | bigint | NO | | FK → users RESTRICT |
| created_at / updated_at | timestamp | YES | | |

Indexes: `(workspace_id, property_id, valid_from)`, `(workspace_id, owner_profile_id)`.
Invariants: `valid_until > valid_from` (app + CHECK where supported); active rows per property sum ≤ 100 % (service); superseded rows are kept forever (history rule).

#### 2.3.6 `property_management_agreements` — NEW (W, anchor)
The mandate under which the company manages a property — **the fee-rule source** for `management_fees`.

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE |
| property_id | bigint | NO | | 🔒 composite → properties RESTRICT |
| owner_profile_id | bigint | NO | | 🔒 composite → owner_profiles RESTRICT — mandating owner (multi-party mandates: additive pivot if ever required) |
| agreement_reference | varchar(60) | NO | | `UNIQUE(workspace_id, agreement_reference)` |
| status | varchar(30) | NO | `draft` | `draft` \| `active` \| `terminated` \| `expired` |
| effective_from | date | NO | | |
| effective_until | date | YES | | |
| management_scope | text | YES | | services agreed |
| fee_type | varchar(30) | YES | | `percentage` \| `fixed_amount` (U5 — no universal rate) |
| fee_value | decimal(12,2) | YES | | percentage value or fixed monthly amount |
| signed_at | timestamp | YES | | |
| created_by_user_id | bigint | NO | | FK → users RESTRICT |
| created_at / updated_at | timestamp | YES | | |

Indexes: `(workspace_id, property_id, status)`.
Invariants: effective ranges for one property do not overlap (service); fee calculation reads the *active* agreement and snapshots its terms into `management_fees`.

#### 2.3.7 `property_media` — NEW (W)
Gallery metadata over the kit's `file_items` (files themselves are never duplicated).

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE |
| property_id | bigint | NO | | 🔒 composite → properties CASCADE |
| file_item_id | bigint | YES | | FK → file_items SET NULL (file removal keeps the metadata row historical) |
| caption | varchar(255) | YES | | |
| display_order | smallint | NO | 0 | |
| is_primary | boolean | NO | false | partial `UNIQUE(property_id) WHERE is_primary` + service check |
| created_at / updated_at | timestamp | YES | | |

Index: `(workspace_id, property_id, display_order)`.

### 2.4 Listings

#### 2.4.1 `property_listings` — NEW (W+B, anchor)
The client-visible advertisement of a unit — deliberately separate from the property record, the unit's condition and the actual occupancy.

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE |
| property_id | bigint | NO | | 🔒 composite → properties RESTRICT |
| property_unit_id | bigint | NO | | 🔒 composite → property_units RESTRICT |
| owner_profile_id | bigint | NO | | 🔒 composite → owner_profiles RESTRICT — current owner at listing time |
| branch_id | bigint | NO | | 🔒 composite → branches RESTRICT (= property's branch) |
| listing_reference | varchar(50) | NO | | `UNIQUE(workspace_id, listing_reference)` (sequence) |
| title | varchar(180) | NO | | |
| description | text | YES | | |
| monthly_rent | decimal(12,2) | NO | | > 0 |
| currency_code | char(3) | NO | `MVR` | |
| minimum_lease_months | smallint | YES | | |
| maximum_lease_months | smallint | YES | | |
| availability_status | varchar(30) | NO | `available` | `available` \| `reserved` \| `rented` \| `under_maintenance` \| `unavailable` — `rented` set only by lease activation (system-written) |
| publication_status | varchar(30) | NO | `draft` | `draft` \| `pending_approval` \| `published` \| `suspended` \| `withdrawn` \| `expired` |
| available_from | date | YES | | |
| published_at | timestamp | YES | | |
| expires_at | timestamp | YES | | |
| created_by_user_id | bigint | NO | | FK → users RESTRICT |
| approved_by_user_id | bigint | YES | | FK → users SET NULL |
| created_at / updated_at | timestamp | YES | | |

Keys: `UNIQUE(workspace_id, listing_reference)` · **anchor** (referenced by viewings, matches, applications).
Indexes: `(workspace_id, publication_status, availability_status)`, `(workspace_id, monthly_rent)`, `(workspace_id, branch_id)`, `(workspace_id, property_unit_id)`.
Invariants: publishable only when the property is approved, the ownership is valid, the unit's `operational_status = active` and the owner profile is active; an active lease forces `availability_status = rented` and suppresses the listing from search; expiry is a scheduled transition.

#### 2.4.2 `listing_status_history` — NEW (W)
Standard shape: `id`, `workspace_id` (CASCADE), `listing_id` FK CASCADE, `old_status`, `new_status`, `changed_by_user_id` SET NULL, `reason` text, `created_at`.

### 2.5 Client acquisition and matching

#### 2.5.1 `client_inquiries` — NEW (W+B, anchor)
One queue for portal inquiries and receptionist walk-ins (reconciliation §5.7).

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE |
| branch_id | bigint | NO | | 🔒 composite → branches RESTRICT |
| listing_id | bigint | YES | | 🔒 composite → property_listings RESTRICT — portal inquiries |
| property_id | bigint | YES | | 🔒 composite → properties RESTRICT (set when listing known; consistency checked in service) |
| client_profile_id | bigint | YES | | 🔒 composite → client_profiles RESTRICT — set once identified |
| assigned_to_user_id | bigint | YES | | FK → users SET NULL |
| inquiry_reference | varchar(50) | NO | | `UNIQUE(workspace_id, inquiry_reference)` |
| contact_name | varchar(120) | YES | | walk-in identity |
| contact_phone | varchar(30) | YES | | |
| contact_email | varchar(190) | YES | | |
| source | varchar(15) | NO | | `portal` \| `phone` \| `walk_in` \| `web` \| `other` |
| subject | varchar(180) | YES | | |
| message | text | YES | | |
| status | varchar(30) | NO | `new` | `new` \| `assigned` \| `in_progress` \| `converted` \| `closed` |
| created_by_user_id | bigint | YES | | FK → users SET NULL |
| created_at / updated_at | timestamp | YES | | |

Keys: **anchor** (referenced by `viewings.inquiry_id`) · `UNIQUE(workspace_id, inquiry_reference)`.
Indexes: `(workspace_id, status, assigned_to_user_id)`, `(workspace_id, branch_id)`.
Invariant: identifiable either by `client_profile_id` or by (`contact_name` + phone/email) — FormRequest rule.

#### 2.5.2 `inquiry_status_history` — NEW (W)
Standard shape; `inquiry_id` FK CASCADE.

#### 2.5.3 `match_runs` — NEW (W, anchor)
One header per matching execution (manual staff run or queued matchmaker job).

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE |
| client_profile_id | bigint | NO | | 🔒 composite → client_profiles RESTRICT |
| client_preference_id | bigint | YES | | 🔒 composite → client_preferences SET NULL (criteria snapshot reference) |
| trigger | varchar(20) | NO | | `manual` \| `listing_published` \| `scheduled` |
| status | varchar(20) | NO | `running` | `running` \| `completed` \| `failed` |
| candidates_evaluated | int | YES | 0 | |
| matches_created | int | YES | 0 | |
| generated_at | timestamp | NO | | |
| generated_by_user_id | bigint | YES | | FK → users SET NULL (staff trigger) |
| created_at / updated_at | timestamp | YES | | |

Keys: **anchor** `UNIQUE(workspace_id, id)` (referenced by `property_matches`).
Index: `(workspace_id, client_profile_id, generated_at)`.

#### 2.5.4 `property_matches` — NEW (W)
Individual traceable recommendations. A match is **never** a reservation or lease.

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE |
| match_run_id | bigint | YES | | 🔒 composite → match_runs **RESTRICT** (NULL = staff-created manual match; run rows cannot be deleted while matches reference them) |
| client_profile_id | bigint | NO | | 🔒 composite → client_profiles RESTRICT |
| client_preference_id | bigint | YES | | 🔒 composite → client_preferences SET NULL |
| listing_id | bigint | NO | | 🔒 composite → property_listings RESTRICT |
| property_unit_id | bigint | NO | | 🔒 composite → property_units RESTRICT (snapshot; survives listing withdrawal) |
| match_score | decimal(5,2) | YES | | |
| match_reason | json | YES | | explanatory metadata only (rent delta, bedroom delta, island match…) |
| match_source | varchar(30) | NO | | `matchmaker` \| `staff` |
| status | varchar(30) | NO | `suggested` | `suggested` \| `contacted` \| `dismissed` \| `converted` |
| generated_at | timestamp | NO | | |
| reviewed_by_user_id | bigint | YES | | FK → users SET NULL |
| created_at / updated_at | timestamp | YES | | |

Keys: `UNIQUE(listing_id, client_profile_id)` (one live recommendation per client per listing).
Indexes: `(workspace_id, client_profile_id, status)`, `(workspace_id, listing_id)`.
Invariants: BR-15 — the matcher's criteria never include `sex`/`date_of_birth` (enforced by fixture + static test); `converted` is written only by the lease service, never directly.

#### 2.5.5 `rental_applications` — NEW (W+B, anchor)
| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE |
| application_reference | varchar(50) | NO | | `UNIQUE(workspace_id, application_reference)` |
| listing_id | bigint | NO | | 🔒 composite → property_listings RESTRICT |
| property_unit_id | bigint | NO | | 🔒 composite → property_units RESTRICT (snapshot) |
| client_profile_id | bigint | NO | | 🔒 composite → client_profiles RESTRICT |
| branch_id | bigint | NO | | 🔒 composite → branches RESTRICT |
| assigned_to_user_id | bigint | YES | | FK → users SET NULL |
| source | varchar(15) | NO | | `client_portal` \| `staff_match` \| `walk_in` |
| requested_start_date | date | NO | | ≥ today at creation |
| requested_duration_months | smallint | NO | | within settings bounds |
| offered_monthly_rent | decimal(12,2) | YES | | negotiated deviation from listing rent |
| currency_code | char(3) | NO | `MVR` | |
| message | text | YES | | |
| status | varchar(30) | NO | `submitted` | `draft` \| `submitted` \| `under_review` \| `additional_information_required` \| `approved` \| `rejected` \| `withdrawn` \| `converted_to_lease` |
| submitted_at | timestamp | NO | | |
| reviewed_by_user_id | bigint | YES | | FK → users SET NULL |
| reviewed_at | timestamp | YES | | |
| decision_reason | varchar(255) | YES | | |
| created_at / updated_at | timestamp | YES | | |

Keys: **anchor** (referenced by `leases.application_id`) · partial `UNIQUE(client_profile_id, property_unit_id) WHERE status IN ('submitted','under_review','additional_information_required','approved')` — BR-33, dual-engine pattern + service check.
Indexes: `(workspace_id, status, submitted_at)`, `(workspace_id, client_profile_id)`, `(workspace_id, branch_id, status)`.
Invariants: application status and unit availability remain independent; only the lease service writes `converted_to_lease`; application documents ride `file_items` (morph alias `rental_application`).

#### 2.5.6 `application_status_history` — NEW (W)
Standard shape; `application_id` FK CASCADE.

### 2.6 Viewings and feedback

#### 2.6.1 `viewings` — NEW (W+B, anchor)
| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE |
| listing_id | bigint | NO | | 🔒 composite → property_listings RESTRICT |
| property_id | bigint | NO | | 🔒 composite → properties RESTRICT (snapshot) |
| property_unit_id | bigint | NO | | 🔒 composite → property_units RESTRICT (snapshot) |
| client_profile_id | bigint | NO | | 🔒 composite → client_profiles RESTRICT |
| branch_id | bigint | NO | | 🔒 composite → branches RESTRICT |
| staff_user_id | bigint | YES | | FK → users RESTRICT — escorting staff; required at completion (BR-42) |
| inquiry_id | bigint | YES | | 🔒 composite → client_inquiries SET NULL — optional origin |
| viewing_reference | varchar(50) | NO | | `UNIQUE(workspace_id, viewing_reference)` |
| scheduled_at | timestamp | YES | | future at scheduling (BR-41) |
| completed_at | timestamp | YES | | |
| status | varchar(30) | NO | `scheduled` | `scheduled` \| `confirmed` \| `completed` \| `cancelled` \| `no_show` \| `rescheduled` |
| staff_notes | text | YES | | private to staff (never owner-facing) |
| cancellation_reason | varchar(255) | YES | | |
| created_at / updated_at | timestamp | YES | | |

Keys: **anchor** `UNIQUE(workspace_id, id)` (referenced by `viewing_feedback`).
Indexes: `(workspace_id, listing_id, scheduled_at)`, `(workspace_id, client_profile_id, scheduled_at)`, `(workspace_id, staff_user_id, scheduled_at)`, `(workspace_id, branch_id, status)`.
Invariants: each escorted visit = one row (repeats = separate rows); owner dashboards derive counts/percentages from these rows — no counter columns anywhere.

#### 2.6.2 `viewing_status_history` — NEW (W)
Standard shape; `viewing_id` FK CASCADE.

#### 2.6.3 `viewing_feedback` — NEW (W, anchor)
One structured feedback record per completed viewing. Privacy by construction: verbatim client words live in `comments` (staff-only policy); the owner sees only `owner_summary` (staff-written, anonymised).

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE |
| viewing_id | bigint | NO | | 🔒 composite → viewings CASCADE · **UNIQUE(viewing_id)** |
| interested | boolean | YES | | client interest outcome (BR-44) |
| sentiment | varchar(20) | YES | | `positive` \| `neutral` \| `negative` |
| comments | text | YES | | verbatim — **staff-only**, never serialized to owners |
| owner_summary | text | YES | | staff-written anonymised note — owner-visible |
| submitted_by_client_profile_id | bigint | YES | | 🔒 composite → client_profiles SET NULL |
| recorded_by_user_id | bigint | NO | | FK → users RESTRICT |
| created_at / updated_at | timestamp | YES | | |

#### 2.6.4 `viewing_feedback_reasons` — NEW (pivot)
| Column | Type | Notes |
|---|---|---|
| viewing_feedback_id | bigint | PK part; 🔒 composite → viewing_feedback CASCADE |
| feedback_category_id | bigint | PK part; FK → viewing_feedback_categories RESTRICT |

INDEX `feedback_category_id` (dashboard reason percentages). One feedback row may carry several standardised reasons.

### 2.7 Leases and contractual records

#### 2.7.1 `leases` — NEW (W+B, anchor)
The legally relevant agreement. The lease row snapshots the parties and terms at signing; history is never rewritten.

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE |
| lease_reference | varchar(60) | NO | | `UNIQUE(workspace_id, lease_reference)` (sequence) |
| application_id | bigint | YES | | 🔒 composite → rental_applications SET NULL — provenance, optional |
| property_id | bigint | NO | | 🔒 composite → properties RESTRICT |
| property_unit_id | bigint | NO | | 🔒 composite → property_units RESTRICT |
| owner_profile_id | bigint | NO | | 🔒 composite → owner_profiles RESTRICT — owner snapshot at signing |
| client_profile_id | bigint | NO | | 🔒 composite → client_profiles RESTRICT — tenant snapshot |
| branch_id | bigint | NO | | 🔒 composite → branches RESTRICT |
| executing_staff_user_id | bigint | NO | | FK → users RESTRICT — FR-1 evidence |
| approved_by_user_id | bigint | YES | | FK → users SET NULL — manager approval (BR-52) |
| approved_at | timestamp | YES | | |
| renewed_from_lease_id | bigint | YES | | self FK SET NULL — successor chain (BR-59) |
| start_date | date | NO | | |
| end_date | date | NO | | > start_date (CHECK where supported) |
| duration_months | smallint | NO | | ≥ 1, consistent with dates (service computes, app validates) |
| monthly_rent | decimal(12,2) | NO | | |
| advance_amount | decimal(12,2) | NO | 0 | |
| security_deposit_amount | decimal(12,2) | NO | 0 | mirrored into `security_deposits` at activation |
| currency_code | char(3) | NO | `MVR` | |
| payment_frequency | varchar(20) | NO | `monthly` | |
| status | varchar(30) | NO | `draft` | `draft` \| `awaiting_signatures` \| `partially_signed` \| `active` \| `expiring` \| `expired` \| `terminated` \| `cancelled` |
| council_registration_ref | varchar(60) | YES | | UD-10 |
| council_registered_on | date | YES | | |
| generated_at | timestamp | YES | | contract generated |
| fully_signed_at | timestamp | YES | | both signatures on the same final version |
| activated_at | timestamp | YES | | |
| terminated_at | timestamp | YES | | |
| termination_reason | text | YES | | |
| renewal_reminder_sent_at | timestamp | YES | | reminder dedupe (BR-85) |
| created_at / updated_at | timestamp | YES | | |

Keys: `UNIQUE(workspace_id, lease_reference)` · **anchor** (referenced by parties, documents, signatures, schedules, payments, deposits, fees, payouts, maintenance) · partial `UNIQUE(property_unit_id) WHERE status IN ('awaiting_signatures','partially_signed','active')` — BR-54 one live lease per unit (dual-engine + service).
Indexes: `(workspace_id, status)`, `(workspace_id, property_unit_id, start_date, end_date)`, `(workspace_id, client_profile_id)`, `(workspace_id, owner_profile_id)`.
Additional parties (co-tenants, guarantors) live in `lease_parties`; the principal pair is on the row (documented blueprint workflow).

#### 2.7.2 `lease_status_history` — NEW (W)
Standard shape; `lease_id` FK CASCADE.

#### 2.7.3 `lease_parties` — NEW (W)
| Column | Type | Null | Notes |
|---|---|---|---|
| id | bigint | NO | PK |
| workspace_id | bigint | NO | FK → workspaces CASCADE |
| lease_id | bigint | NO | FK → leases RESTRICT |
| owner_profile_id | bigint | YES | 🔒 composite → owner_profiles RESTRICT |
| client_profile_id | bigint | YES | 🔒 composite → client_profiles RESTRICT |
| party_role | varchar(30) | NO | `co_tenant` \| `guarantor` \| `co_owner` |
| created_at / updated_at | timestamp | YES | |

Invariant: exactly one of the two profile FKs is set (app rule + CHECK where supported).

#### 2.7.4 `lease_documents` — NEW (W, anchor)
Versioned contractual records (absorbs the docs' `lease_versions`). Signed versions are immutable.

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE |
| lease_id | bigint | NO | | FK → leases RESTRICT |
| document_version | smallint | NO | | sequential from 1 · `UNIQUE(lease_id, document_version)` |
| document_type | varchar(30) | NO | `contract` | `contract` \| `annexure` |
| terms_snapshot | json | YES | | exact agreed terms at this version (rent, deposit, advance, term, clauses) |
| file_item_id | bigint | YES | | FK → file_items SET NULL — the generated/signed PDF |
| document_hash | char(64) | YES | | SHA-256 of the final file; set at generation, immutable thereafter |
| is_final | boolean | NO | false | true once signed |
| generated_at | timestamp | YES | | |
| created_by_user_id | bigint | NO | | FK → users RESTRICT |
| created_at / updated_at | timestamp | YES | | |

Keys: **anchor** `UNIQUE(workspace_id, id)` (referenced by `lease_signatures`).
Invariants: a version that carries at least one signature can never be edited or overwritten (service + RESTRICT); a terms change ⇒ a **new** version; old signatures are voided, never mutated.

#### 2.7.5 `lease_signatures` — NEW (W)
Dual-signature evidence. Signatures are created as `pending` placeholders when a document is generated; they flip to `signed`/`declined`/`voided` — never deleted.

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE |
| lease_id | bigint | NO | | FK → leases RESTRICT (denormalised for direct lease queries) |
| lease_document_id | bigint | NO | | 🔒 composite → lease_documents RESTRICT |
| signer_user_id | bigint | NO | | FK → users RESTRICT — must match a lease party |
| owner_profile_id | bigint | YES | | 🔒 composite → owner_profiles RESTRICT (signer identity) |
| client_profile_id | bigint | YES | | 🔒 composite → client_profiles RESTRICT |
| signer_role | varchar(30) | NO | | `owner` \| `client` · `UNIQUE(lease_document_id, signer_role)` |
| signature_method | varchar(30) | YES | | `typed_name` \| `drawn` |
| typed_name | varchar(160) | YES | | |
| signature_file_item_id | bigint | YES | | FK → file_items SET NULL (drawn image) |
| signature_reference | varchar(150) | YES | | external evidence reference |
| document_hash_at_signing | char(64) | YES | | must equal the document's hash at signing (mismatch ⇒ rejected) |
| status | varchar(20) | NO | `pending` | `pending` \| `signed` \| `declined` \| `voided` |
| signed_at | timestamp | YES | | |
| ip_address | varchar(45) | YES | | |
| user_agent | text | YES | | |
| consent_text_version | varchar(20) | YES | | wording shown |
| decline_reason | varchar(255) | YES | | |
| created_at / updated_at | timestamp | YES | | |

Invariants: lease reaches `fully_signed_at` only when owner AND client signatures are `signed` against the same `is_final` document version with matching hashes; a version bump voids pending signatures (status write, row kept).

### 2.8 Financial management

#### 2.8.1 `rent_schedules` — NEW (W, anchor)
Expected rent per period — the receivable side. Paid/overdue/partially-paid are **derived** (from payments + allocations + due date), never stored.

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE |
| lease_id | bigint | NO | | 🔒 composite → leases RESTRICT |
| type | varchar(20) | NO | `monthly_rent` | `monthly_rent` \| `advance_rent` \| `other` (deposits are **not** schedules — see §2.8.4) |
| period_start / period_end | date | YES | | rent period (NULL for `other`) |
| due_date | date | NO | | |
| amount_due | decimal(12,2) | NO | | > 0 |
| currency_code | char(3) | NO | `MVR` | |
| voided_at | timestamp | YES | | NULL = active; voids are recorded, rows never deleted |
| void_reason | varchar(255) | YES | | |
| created_at / updated_at | timestamp | YES | | |

Keys: `UNIQUE(lease_id, type, period_start)` · **anchor** `UNIQUE(workspace_id, id)` (referenced by `payment_allocations`, `management_fees`).
Indexes: `(workspace_id, due_date, voided_at)` (overdue scan), `(workspace_id, lease_id, due_date)`.
Generation: at activation (advance + first period) and by the scheduler for subsequent periods per `payment_frequency`; terms never regenerate retroactively (void + recreate only with reason).

#### 2.8.2 `payments` — NEW (W+B, anchor) — immutable ledger
Append-only money-in record (NFR-D01): rows are never updated or deleted; corrections are new rows (`kind = refund` / `reversal`). Realises the blueprint's payment-status vocabulary as derived state.

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE |
| payment_reference | varchar(60) | NO | | `UNIQUE(workspace_id, payment_reference)` (sequence) |
| receipt_number | varchar(30) | NO | | `UNIQUE(workspace_id, receipt_number)` — the receipt is the row (absorbs blueprint §10.8) |
| kind | varchar(10) | NO | `receipt` | `receipt` \| `refund` \| `reversal` — direction of money |
| client_profile_id | bigint | NO | | 🔒 composite → client_profiles RESTRICT — payer |
| lease_id | bigint | YES | | 🔒 composite → leases RESTRICT — NULL only for refunds not tied to a lease |
| branch_id | bigint | NO | | 🔒 composite → branches RESTRICT |
| payment_method | varchar(20) | NO | | `bank_deposit` \| `bank_transfer` \| `cash` \| `other` |
| external_transaction_reference | varchar(150) | YES | | partial `UNIQUE(workspace_id, external_transaction_reference) WHERE NOT NULL` (§17.5.4 anti-double-entry) |
| amount | decimal(12,2) | NO | | > 0 always; `kind` gives direction |
| currency_code | char(3) | NO | `MVR` | |
| received_on | date | NO | | value date |
| received_at | timestamp | NO | | recording time |
| recorded_by_user_id | bigint | NO | | FK → users RESTRICT |
| reverses_payment_id | bigint | YES | | self FK RESTRICT — set when `kind = reversal` |
| proof_file_item_id | bigint | YES | | FK → file_items SET NULL — deposit slip |
| notes | varchar(255) | YES | | |
| created_at / updated_at | timestamp | YES | | updated_at never written after insert (ArchTest guard) |

Keys: **anchor** `UNIQUE(workspace_id, id)` (referenced by `payment_allocations`, `deposit_transactions`, `owner_payout_items`).
Indexes: `(workspace_id, received_at)`, `(workspace_id, client_profile_id)`, `(workspace_id, lease_id)`, `(workspace_id, branch_id, received_on)`.

#### 2.8.3 `payment_allocations` — NEW (W)
Connects a payment to one or more rent schedules; many-to-many with soft reversal.

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE |
| payment_id | bigint | NO | | 🔒 composite → payments RESTRICT |
| rent_schedule_id | bigint | NO | | 🔒 composite → rent_schedules RESTRICT |
| allocated_amount | decimal(12,2) | NO | | > 0 |
| allocated_at | timestamp | NO | | |
| allocated_by_user_id | bigint | NO | | FK → users RESTRICT |
| reversed_at | timestamp | YES | | soft reversal — the row stays, traceable |
| reversed_by_user_id | bigint | YES | | FK → users SET NULL |
| reversal_reason | varchar(255) | YES | | |
| created_at | timestamp | YES | | no `updated_at` — corrections are reversals, not edits |

Keys: partial `UNIQUE(payment_id, rent_schedule_id) WHERE reversed_at IS NULL`.
Indexes: `(workspace_id, payment_id)`, `(workspace_id, rent_schedule_id)`.
Invariants: Σ active allocations of a payment ≤ payment.amount; Σ active allocations of a schedule ≤ schedule.amount_due (overpayments stay unallocated on the payment and are returned via a `refund` row); all writes transactional.

#### 2.8.4 `security_deposits` — NEW (W, anchor)
The deposit obligation — kept strictly separate from rent receivables.

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE |
| lease_id | bigint | NO | | 🔒 composite → leases RESTRICT · **UNIQUE(lease_id)** (one deposit per lease) |
| deposit_reference | varchar(50) | NO | | `UNIQUE(workspace_id, deposit_reference)` |
| required_amount | decimal(12,2) | NO | | |
| received_amount | decimal(12,2) | NO | 0 | service-maintained = Σ received transactions |
| refunded_amount | decimal(12,2) | NO | 0 | service-maintained |
| currency_code | char(3) | NO | `MVR` | |
| status | varchar(30) | NO | `pending` | `pending` \| `held` \| `partially_refunded` \| `refunded` \| `forfeited` |
| created_at / updated_at | timestamp | YES | | |

Keys: `UNIQUE(lease_id)` · **anchor** `UNIQUE(workspace_id, id)` (referenced by `deposit_transactions`).

#### 2.8.5 `deposit_transactions` — NEW (W)
Append-only deposit movements; the balance is always derived.

| Column | Type | Null | Notes |
|---|---|---|---|
| id | bigint | NO | PK |
| workspace_id | bigint | NO | FK → workspaces CASCADE |
| security_deposit_id | bigint | NO | 🔒 composite → security_deposits RESTRICT |
| payment_id | bigint | YES | 🔒 composite → payments RESTRICT (received/refund rows referencing the ledger) |
| transaction_type | varchar(30) | NO | `received` \| `deduction` \| `refund` \| `adjustment` |
| amount | decimal(12,2) | NO | > 0; direction from type |
| description | text | YES | **required** for deductions (service rule, §17.5.6) |
| transaction_date | timestamp | NO | |
| recorded_by_user_id | bigint | NO | FK → users RESTRICT |
| created_at | timestamp | YES | append-only — no updates |

Index: `(workspace_id, security_deposit_id, created_at)`.

#### 2.8.6 `management_fees` — NEW (W, anchor)
Fee rows computed from the **actual management agreement** (never a universal rate).

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE |
| lease_id | bigint | NO | | 🔒 composite → leases RESTRICT |
| owner_profile_id | bigint | NO | | 🔒 composite → owner_profiles RESTRICT |
| rent_schedule_id | bigint | YES | | 🔒 composite → rent_schedules RESTRICT — the rent row the fee is computed on (NULL for fixed periodic fees) |
| fee_type | varchar(30) | NO | | snapshot from agreement: `percentage` \| `fixed_amount` |
| fee_rate | decimal(7,4) | YES | | snapshot (percentage type) |
| fee_amount | decimal(12,2) | NO | | |
| currency_code | char(3) | NO | `MVR` | |
| status | varchar(30) | NO | `calculated` | `calculated` \| `applied` \| `void` |
| calculated_at | timestamp | NO | | |
| created_at / updated_at | timestamp | YES | | |

Keys: partial `UNIQUE(lease_id, rent_schedule_id) WHERE status <> 'void'` (one live fee per schedule; NULL schedules excluded — service checks fixed-fee duplication per period) · **anchor** `UNIQUE(workspace_id, id)` (referenced by `owner_payout_items`).
Index: `(workspace_id, lease_id, status)`.

#### 2.8.7 `owner_payouts` — NEW (W+B, anchor)
| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE |
| payout_reference | varchar(60) | NO | | `UNIQUE(workspace_id, payout_reference)` (sequence) |
| owner_profile_id | bigint | NO | | 🔒 composite → owner_profiles RESTRICT |
| lease_id | bigint | NO | | 🔒 composite → leases RESTRICT |
| property_id | bigint | NO | | 🔒 composite → properties RESTRICT (snapshot for owner dashboards) |
| period_month | date | NO | | first day of month · `UNIQUE(lease_id, period_month)` |
| gross_rent | decimal(12,2) | NO | 0 | rent received in period (cash basis, UD-03) |
| management_fee | decimal(12,2) | NO | 0 | |
| other_deductions | decimal(12,2) | NO | 0 | |
| net_amount | decimal(12,2) | NO | 0 | = gross − fee − deductions (asserted) |
| currency_code | char(3) | NO | `MVR` | |
| payment_method | varchar(20) | NO | `bank_transfer` | |
| transaction_reference | varchar(150) | YES | | bank confirmation |
| status | varchar(30) | NO | `calculated` | `calculated` \| `approved` \| `paid` \| `void` |
| approved_by_user_id | bigint | YES | | FK → users SET NULL |
| approved_at | timestamp | YES | | |
| paid_on | date | YES | | |
| processed_by_user_id | bigint | YES | | FK → users SET NULL |
| statement_file_item_id | bigint | YES | | FK → file_items SET NULL — generated statement PDF |
| created_at / updated_at | timestamp | YES | | |

Keys: **anchor** `UNIQUE(workspace_id, id)` (referenced by `owner_payout_items`).
Indexes: `(workspace_id, owner_profile_id, status)`, `(workspace_id, lease_id, period_month)`.
The statement is generated output (`statement_file_item_id`) — no `owner_statements` table (reconciliation §5.9).

#### 2.8.8 `owner_payout_items` — NEW (W)
Traceable line items; explicit FKs, no polymorphism.

| Column | Type | Null | Notes |
|---|---|---|---|
| id | bigint | NO | PK |
| workspace_id | bigint | NO | FK → workspaces CASCADE |
| owner_payout_id | bigint | NO | 🔒 composite → owner_payouts RESTRICT |
| item_type | varchar(30) | NO | `rent_receipt` \| `management_fee` \| `deduction` \| `adjustment` |
| payment_id | bigint | YES | 🔒 composite → payments RESTRICT (rent receipt lines) |
| management_fee_id | bigint | YES | 🔒 composite → management_fees RESTRICT (fee lines) |
| description | varchar(255) | NO | |
| amount | decimal(12,2) | NO | positive; `item_type` determines the sign in totals |
| created_at | timestamp | YES | append-only |

Invariant: exactly one of `payment_id` / `management_fee_id` set (app + CHECK where supported); header totals == Σ items (asserted by service and tested).

#### 2.8.9 `owner_payout_status_history` — NEW (W)
Standard shape; `owner_payout_id` FK CASCADE; `remarks` text.

### 2.9 Maintenance

#### 2.9.1 `maintenance_requests` — NEW (W+B, anchor)
| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE |
| request_reference | varchar(50) | NO | | `UNIQUE(workspace_id, request_reference)` |
| property_id | bigint | NO | | 🔒 composite → properties RESTRICT |
| property_unit_id | bigint | YES | | 🔒 composite → property_units RESTRICT |
| lease_id | bigint | YES | | 🔒 composite → leases RESTRICT — active-lease context |
| owner_profile_id | bigint | YES | | 🔒 composite → owner_profiles RESTRICT — when owner-reported |
| client_profile_id | bigint | YES | | 🔒 composite → client_profiles RESTRICT — when client-reported |
| reported_by_user_id | bigint | NO | | FK → users RESTRICT |
| branch_id | bigint | NO | | 🔒 composite → branches RESTRICT |
| category | varchar(20) | NO | `other` | `plumbing` \| `electrical` \| `appliance` \| `structural` \| `furniture` \| `other` (docs enum; master table descoped) |
| priority | varchar(20) | NO | `normal` | `low` \| `normal` \| `high` \| `urgent` |
| title | varchar(180) | NO | | |
| description | text | NO | | |
| status | varchar(30) | NO | `submitted` | `submitted` \| `assigned` \| `in_progress` \| `awaiting_approval` \| `on_hold` \| `resolved` \| `closed` \| `cancelled` |
| assigned_to_user_id | bigint | YES | | FK → users SET NULL |
| submitted_at | timestamp | NO | | |
| triaged_at / resolved_at / closed_at | timestamp | YES | | |
| resolution_notes | text | YES | | |
| created_at / updated_at | timestamp | YES | | |

Keys: **anchor** `UNIQUE(workspace_id, id)` (referenced by its updates, costs and history).
Indexes: `(workspace_id, status, priority)`, `(workspace_id, assigned_to_user_id)`, `(workspace_id, submitted_at)`, `(workspace_id, property_id)`.
Invariant: reporter is identified by `reported_by_user_id` plus exactly the matching profile FK (owner XOR client, or neither for staff reports).

#### 2.9.2 `maintenance_status_history` — NEW (W)
Standard shape; `maintenance_request_id` FK CASCADE.

#### 2.9.3 `maintenance_updates` — NEW (W)
Immutable timeline rows (created_at only).

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE |
| maintenance_request_id | bigint | NO | | 🔒 composite → maintenance_requests CASCADE |
| updated_by_user_id | bigint | NO | | FK → users RESTRICT |
| update_type | varchar(30) | NO | `note` | `note` \| `status_change` \| `assignment` \| `cost_added` \| `resolution` |
| message | text | NO | | |
| from_status / to_status | varchar(30) | YES | | transition record when `update_type = status_change` |
| is_owner_visible | boolean | NO | false | |
| is_client_visible | boolean | NO | false | BR-82 — internal notes never serialize to portals |
| created_at | timestamp | YES | | |

Index: `(maintenance_request_id, created_at)`.

#### 2.9.4 `maintenance_costs` — NEW (W)
| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| id | bigint | NO | auto | PK |
| workspace_id | bigint | NO | | FK → workspaces CASCADE |
| maintenance_request_id | bigint | NO | | 🔒 composite → maintenance_requests RESTRICT |
| description | varchar(255) | NO | | |
| amount | decimal(12,2) | NO | | > 0 |
| currency_code | char(3) | NO | `MVR` | |
| recorded_by_user_id | bigint | NO | | FK → users RESTRICT |
| approved_by_user_id | bigint | YES | | FK → users SET NULL |
| approved_at | timestamp | YES | | approved rows become immutable (service) |
| recorded_at | timestamp | NO | | |
| created_at / updated_at | timestamp | YES | | |

Index: `(maintenance_request_id)`. Responsibility (owner/client/company) follows the request's lease/ownership context; a billing integration is additive later.

### 2.10 Communication and notifications

#### 2.10.1 `conversations` — EXTENDED (existing kit table; additive only)
| Added column | Type | Null | Default | Notes |
|---|---|---|---|---|
| kind | varchar(12) | NO | `internal` | `internal` (kit personal chat, unchanged behaviour) \| `mediated` (business thread with owner/client + staff, BR-84) |
| context_type | varchar(20) | YES | | morph alias of the business subject: `property` \| `application` \| `lease` \| `maintenance` |
| context_id | bigint | YES | | id of the subject |
| workspace_id | bigint | YES | | FK → workspaces SET NULL — NULL for kit personal chats |
| branch_id | bigint | YES | | FK → branches SET NULL — supervising branch |

New indexes: `(context_type, context_id)`, `(workspace_id, kind)`. Existing kit columns/indexes untouched; all existing chat tests keep passing.
Access policy: mediated-thread visibility = explicit participants ∪ staff with branch authority over `branch_id`; owners/clients can never start direct owner↔client threads (AC-9.3); internal notes stay in `maintenance_updates`/activity log, not in client-visible threads.

#### 2.10.2 `notification_delivery_logs` — NEW (W)
| Column | Type | Null | Notes |
|---|---|---|---|
| id | bigint | NO | PK |
| workspace_id | bigint | NO | FK → workspaces CASCADE |
| user_id | bigint | YES | FK → users SET NULL |
| notification_type | varchar(50) | NO | e.g. `lease_renewal_reminder`, `payment_recorded`, `maintenance_submitted` |
| channel | varchar(20) | NO | `mail` \| `sms` \| `database` \| `broadcast` |
| recipient_reference | varchar(255) | NO | masked destination (email/phone) |
| related_type / related_id | varchar(50) / bigint | YES | lightweight pointer (log only — never a query join target) |
| provider_reference | varchar(150) | YES | provider message id |
| status | varchar(30) | NO | `sent` \| `delivered` \| `failed` \| `bounced` |
| attempted_at | timestamp | NO | |
| delivered_at | timestamp | YES | |
| failure_reason | text | YES | |
| created_at | timestamp | YES | |

Indexes: `(workspace_id, attempted_at)`, `(workspace_id, status)`, `(related_type, related_id)`.
Rule: no message bodies, no credentials, no sensitive values.

---

## 3. Mermaid ER diagram

Cardinalities match §2 exactly. History/pivot tables are drawn without attribute blocks to keep the diagram renderable.

```mermaid
erDiagram
    WORKSPACES ||--o{ BRANCHES : ""
    WORKSPACES ||--o{ WORKSPACE_SEQUENCES : ""
    WORKSPACES ||--o{ IDENTITY_REGISTRY : ""
    WORKSPACES ||--o{ OWNER_PROFILES : ""
    WORKSPACES ||--o{ CLIENT_PROFILES : ""
    WORKSPACES ||--o{ CLIENT_PREFERENCES : ""
    WORKSPACES ||--o{ PROPERTY_REGISTRATIONS : ""
    WORKSPACES ||--o{ PROPERTIES : ""
    WORKSPACES ||--o{ PROPERTY_UNITS : ""
    WORKSPACES ||--o{ PROPERTY_LISTINGS : ""
    WORKSPACES ||--o{ CLIENT_INQUIRIES : ""
    WORKSPACES ||--o{ MATCH_RUNS : ""
    WORKSPACES ||--o{ RENTAL_APPLICATIONS : ""
    WORKSPACES ||--o{ VIEWINGS : ""
    WORKSPACES ||--o{ LEASES : ""
    WORKSPACES ||--o{ RENT_SCHEDULES : ""
    WORKSPACES ||--o{ PAYMENTS : ""
    WORKSPACES ||--o{ PAYMENT_ALLOCATIONS : ""
    WORKSPACES ||--o{ SECURITY_DEPOSITS : ""
    WORKSPACES ||--o{ DEPOSIT_TRANSACTIONS : ""
    WORKSPACES ||--o{ MANAGEMENT_FEES : ""
    WORKSPACES ||--o{ OWNER_PAYOUTS : ""
    WORKSPACES ||--o{ MAINTENANCE_REQUESTS : ""
    WORKSPACES ||--o{ NOTIFICATION_DELIVERY_LOGS : ""

    USERS ||--o{ OWNER_PROFILES : "1..n per workspace (RESTRICT)"
    USERS ||--o{ CLIENT_PROFILES : "1..n per workspace (RESTRICT)"
    BRANCHES ||--o{ BRANCH_USER : "staff assignments (existing)"
    USERS ||--o{ BRANCH_USER : ""

    IDENTITY_REGISTRY |o..o| OWNER_PROFILES : "max 1 owner profile"
    IDENTITY_REGISTRY |o..o| CLIENT_PROFILES : "max 1 client profile"
    CLIENT_PROFILES ||--o{ CLIENT_PREFERENCES : ""
    CLIENT_PREFERENCES ||--o{ CLIENT_PREFERRED_ISLANDS : ""
    ISLANDS ||--o{ CLIENT_PREFERRED_ISLANDS : ""
    CLIENT_PREFERENCES ||--o{ CLIENT_PREFERRED_LOCAL_AREAS : ""
    LOCAL_AREAS ||--o{ CLIENT_PREFERRED_LOCAL_AREAS : ""
    CLIENT_PREFERENCES ||--o{ CLIENT_PREFERRED_PROPERTY_TYPES : ""
    PROPERTY_TYPES ||--o{ CLIENT_PREFERRED_PROPERTY_TYPES : ""

    OWNER_PROFILES ||--o{ PROPERTY_REGISTRATIONS : "submits"
    ISLANDS ||--o{ PROPERTY_REGISTRATIONS : "location"
    PROPERTY_REGISTRATIONS |o..o| PROPERTIES : "approved_property_id (unique)"
    PROPERTY_REGISTRATIONS ||--o{ PROPERTY_REGISTRATION_HISTORY : ""

    PROPERTIES ||--o{ PROPERTY_UNITS : "1..n units"
    PROPERTIES ||--o{ PROPERTY_OWNERSHIPS : "dated history"
    OWNER_PROFILES ||--o{ PROPERTY_OWNERSHIPS : ""
    PROPERTIES ||--o{ PROPERTY_MANAGEMENT_AGREEMENTS : ""
    OWNER_PROFILES ||--o{ PROPERTY_MANAGEMENT_AGREEMENTS : "mandating owner"
    PROPERTIES ||--o{ PROPERTY_MEDIA : ""

    PROPERTIES ||--o{ PROPERTY_LISTINGS : ""
    PROPERTY_UNITS ||--o{ PROPERTY_LISTINGS : "1..n over time"
    OWNER_PROFILES ||--o{ PROPERTY_LISTINGS : ""
    PROPERTY_LISTINGS ||--o{ LISTING_STATUS_HISTORY : ""

    PROPERTY_LISTINGS ||--o{ CLIENT_INQUIRIES : ""
    CLIENT_PROFILES ||--o{ CLIENT_INQUIRIES : ""
    CLIENT_INQUIRIES ||--o{ INQUIRY_STATUS_HISTORY : ""

    CLIENT_PROFILES ||--o{ MATCH_RUNS : ""
    MATCH_RUNS ||--o{ PROPERTY_MATCHES : "run header"
    PROPERTY_LISTINGS ||--o{ PROPERTY_MATCHES : "unique per client"
    CLIENT_PROFILES ||--o{ PROPERTY_MATCHES : ""

    PROPERTY_LISTINGS ||--o{ RENTAL_APPLICATIONS : ""
    CLIENT_PROFILES ||--o{ RENTAL_APPLICATIONS : "BR-33 one open"
    PROPERTY_UNITS ||--o{ RENTAL_APPLICATIONS : "snapshot"
    RENTAL_APPLICATIONS ||--o{ APPLICATION_STATUS_HISTORY : ""

    PROPERTY_LISTINGS ||--o{ VIEWINGS : ""
    CLIENT_PROFILES ||--o{ VIEWINGS : ""
    CLIENT_INQUIRIES |o..o{ VIEWINGS : "optional origin"
    VIEWINGS ||--o| VIEWING_FEEDBACK : "unique 1:1"
    VIEWING_FEEDBACK ||--o{ VIEWING_FEEDBACK_REASONS : ""
    VIEWING_FEEDBACK_CATEGORIES ||--o{ VIEWING_FEEDBACK_REASONS : ""
    VIEWINGS ||--o{ VIEWING_STATUS_HISTORY : ""

    RENTAL_APPLICATIONS |o..o| LEASES : "provenance"
    PROPERTY_UNITS ||--o{ LEASES : "BR-54 one live"
    OWNER_PROFILES ||--o{ LEASES : "snapshot"
    CLIENT_PROFILES ||--o{ LEASES : "snapshot"
    LEASES ||--o{ LEASE_PARTIES : "co-tenants/guarantors"
    LEASES ||--o{ LEASE_DOCUMENTS : "versions, immutable"
    LEASE_DOCUMENTS ||--o{ LEASE_SIGNATURES : "UNIQUE per role"
    LEASES ||--o{ LEASE_STATUS_HISTORY : ""
    LEASES |o..o| LEASES : "renewed_from (successor)"

    LEASES ||--o{ RENT_SCHEDULES : "expected rent"
    PAYMENTS ||--o{ PAYMENT_ALLOCATIONS : "immutable ledger"
    RENT_SCHEDULES ||--o{ PAYMENT_ALLOCATIONS : "derived settlement"
    LEASES ||--o| SECURITY_DEPOSITS : "one deposit"
    SECURITY_DEPOSITS ||--o{ DEPOSIT_TRANSACTIONS : "append-only"
    PAYMENTS |o..o{ DEPOSIT_TRANSACTIONS : "linked movements"
    LEASES ||--o{ MANAGEMENT_FEES : "per agreement terms"
    LEASES ||--o{ OWNER_PAYOUTS : "unique per month"
    OWNER_PAYOUTS ||--o{ OWNER_PAYOUT_ITEMS : "traceable lines"
    OWNER_PAYOUTS ||--o{ OWNER_PAYOUT_STATUS_HISTORY : ""

    PROPERTIES ||--o{ MAINTENANCE_REQUESTS : ""
    PROPERTY_UNITS |o..o{ MAINTENANCE_REQUESTS : ""
    LEASES |o..o{ MAINTENANCE_REQUESTS : "context"
    MAINTENANCE_REQUESTS ||--o{ MAINTENANCE_UPDATES : "visibility flags"
    MAINTENANCE_REQUESTS ||--o{ MAINTENANCE_COSTS : ""
    MAINTENANCE_REQUESTS ||--o{ MAINTENANCE_STATUS_HISTORY : ""

    CONVERSATIONS ||--o| PROPERTIES : "context_type/context_id"
    CONVERSATIONS {
        bigint id PK
        string kind "internal | mediated"
        string context_type "nullable alias"
        bigint context_id "nullable"
        bigint workspace_id FK "nullable"
        bigint branch_id FK "nullable"
    }
    PROPERTIES {
        bigint id PK
        bigint workspace_id FK
        string property_code "UNIQUE per ws"
        bigint island_id FK
        bigint local_area_id FK
        bigint branch_id FK "composite FK"
        string operational_status
    }
    PROPERTY_UNITS {
        bigint id PK
        bigint workspace_id FK
        bigint property_id FK "composite FK"
        string unit_code "UNIQUE per ws+property"
        string operational_status "condition"
    }
    LEASES {
        bigint id PK
        bigint workspace_id FK
        string lease_reference "UNIQUE per ws"
        bigint property_unit_id FK
        bigint owner_profile_id FK
        bigint client_profile_id FK
        date start_date
        date end_date
        decimal monthly_rent
        string status "draft..expired"
    }
    IDENTITY_REGISTRY {
        bigint id PK
        bigint workspace_id FK
        string document_type
        text id_number_encrypted "dedicated key"
        char id_hash "HMAC blind index"
    }
    OWNER_PROFILES {
        bigint id PK
        bigint workspace_id FK
        bigint user_id FK "RESTRICT"
        bigint branch_id FK "nullable, composite"
        bigint identity_registry_id FK "unique"
        string status
        timestamp phone_verified_at
    }
    PAYMENTS {
        bigint id PK
        bigint workspace_id FK
        string kind "receipt|refund|reversal"
        decimal amount "always positive"
        string receipt_number "UNIQUE per ws"
        bigint reverses_payment_id FK
    }
```

---

## 4. Complete relationship map (concise)

**Organisation (existing):** workspaces → branches → branch_user → users; branches.manager_id → users; branches ↔ islands via branch_service_areas (composite FK).

**Identity:** users 1—0..n owner/client profiles (per workspace, RESTRICT); identity_registry 1—0..1 owner profile, 1—0..1 client profile (same row allowed for dual-role users); client_profiles 1—n client_preferences 1—n preferred islands/local areas/property types → geography/property_types.

**Property:** islands 1—n local_areas; properties n—1 island (+optional local_area); properties 1—n units; properties 1—n ownerships n—1 owner_profiles (dated); properties 1—n agreements n—1 owner_profiles; properties 1—n media → file_items; registrations n—1 owner_profiles, 0..1—1 properties (approved_property_id).

**Discovery:** listings n—1 unit (n over time), n—1 property, n—1 owner, n—1 branch; inquiries 0..1—1 listing/profile, n—1 branch; match_runs 1—n matches; matches n—1 listing, n—1 client (unique pair); applications n—1 listing/client/unit/branch.

**Viewings:** viewings n—1 listing (with property/unit snapshots), n—1 client, n—1 branch, 0..1—1 inquiry, 0..1—1 escort staff; viewings 1—0..1 feedback 1—n reasons n—1 categories.

**Leases:** leases n—1 unit (one live per unit), n—1 application (provenance), snapshots of owner/client; leases 1—n parties, 1—n documents 1—n signatures; leases self-renewal chain; leases 1—n status history.

**Finance:** leases 1—n rent_schedules; payments 1—n allocations n—1 rent_schedules; leases 1—1 security_deposits 1—n deposit_transactions (0..1—1 payments); leases 1—n management_fees (0..1—1 rent_schedules); leases 1—n owner_payouts 1—n payout_items (→ payments / management_fees).

**Maintenance:** requests n—1 property (0..1 unit, 0..1 lease, 0..1 owner/client profile, n—1 branch); 1—n updates/costs/history.

**Communication:** conversations (extended) 0..1—1 business context via (context_type, context_id) + workspace/branch; all domains → activity log; notification_delivery_logs per attempt.

---

## 5. Migration dependency order

Each migration is additive (except the two profile rebuilds, which follow the approved precursor M4–M8 copy-swap pattern), carries `down()`, and never edits an existing phase migration. Phase mapping in Deliverable 3.

| # | Migration | Depends on |
|---|---|---|
| 1 | `create_workspace_sequences_table` | — |
| 2 | `create_property_types_table` (+ seeder) | — |
| 3 | `create_identity_registry_table` | — |
| 4 | `augment_owner_profiles` (rebuild: columns, FKs, uniques, soft deletes) | 3 |
| 5 | `augment_client_profiles` (rebuild, + `nationality_country_id`) | 3 |
| 6 | `backfill_profile_workspaces` (data) | 4, 5 |
| 7 | `backfill_identity_registry` (data: encrypt + HMAC + link; encrypt bank fields) | 4, 6 |
| 8 | `finalize_profiles` (drop legacy `id_*` columns; enforce NOT NULL) | 6, 7 + validations V1–V6 |
| 9 | `create_client_preferences_table` | 5 |
| 10 | `create_client_preferred_islands_table` | 9 |
| 11 | `create_client_preferred_local_areas_table` | 9 |
| 12 | `create_client_preferred_property_types_table` | 9, 2 |
| 13 | `backfill_client_preferences` (data: default row per client; parse `preferred_islands` onto islands) | 9–11 |
| 14 | `create_properties_table` | 1, 2 |
| 15 | `create_property_units_table` | 14 |
| 16 | `create_property_registrations_table` | 4, 14 |
| 17 | `create_property_registration_history_table` | 16 |
| 18 | `create_property_ownerships_table` | 4, 14 |
| 19 | `create_property_management_agreements_table` | 4, 14 |
| 20 | `create_property_media_table` | 14 |
| 21 | `create_property_listings_table` | 14, 15, 4 |
| 22 | `create_listing_status_history_table` | 21 |
| 23 | `create_client_inquiries_table` | 21, 14, 5 |
| 24 | `create_inquiry_status_history_table` | 23 |
| 25 | `create_match_runs_table` | 5, 9 |
| 26 | `create_property_matches_table` | 25, 21, 15, 5 |
| 27 | `create_rental_applications_table` | 21, 15, 5 |
| 28 | `create_application_status_history_table` | 27 |
| 29 | `create_viewings_table` | 21, 14, 15, 5, 23 |
| 30 | `create_viewing_status_history_table` | 29 |
| 31 | `create_viewing_feedback_categories_table` (+ seeder) | — |
| 32 | `create_viewing_feedback_table` | 29 |
| 33 | `create_viewing_feedback_reasons_table` | 32, 31 |
| 34 | `create_leases_table` | 27, 14, 15, 4, 5 |
| 35 | `create_lease_status_history_table` | 34 |
| 36 | `create_lease_parties_table` | 34, 4, 5 |
| 37 | `create_lease_documents_table` | 34 |
| 38 | `create_lease_signatures_table` | 37 |
| 39 | `create_rent_schedules_table` | 34 |
| 40 | `create_payments_table` | 5, 34 |
| 41 | `create_payment_allocations_table` | 40, 39 |
| 42 | `create_security_deposits_table` | 34 |
| 43 | `create_deposit_transactions_table` | 42, 40 |
| 44 | `create_management_fees_table` | 34, 4, 39 |
| 45 | `create_owner_payouts_table` | 4, 34, 14 |
| 46 | `create_owner_payout_items_table` | 45, 40, 44 |
| 47 | `create_owner_payout_status_history_table` | 45 |
| 48 | `create_maintenance_requests_table` | 14, 15, 34, 4, 5 |
| 49 | `create_maintenance_status_history_table` | 48 |
| 50 | `create_maintenance_updates_table` | 48 |
| 51 | `create_maintenance_costs_table` | 48 |
| 52 | `add_business_context_to_conversations_table` (additive) | 14, 34, 48 |
| 53 | `create_notification_delivery_logs_table` | — |

Compatibility gates: after 1–8 the full Pest suite must be green (known environmental set aside) and `migrate:fresh --seed` must pass; the same gate repeats at the end of every roadmap phase (Deliverable 3 §7).

## 6. Seed-data dependency order

```
RoleAndPermissionSeeder → WorkspaceSeeder → UserSeeder → EmailTemplateSeeder
→ ModuleSeeder                    (module rows added per roadmap phase)
→ GeographySeeder → BranchSeeder → BranchServiceAreaSeeder            [existing]
→ PropertyTypeSeeder                                                  [R2]
→ ViewingFeedbackCategorySeeder                                       [R5]
→ ProfileDemoSeeder            owners/clients → identities → preferences [R1]
→ PropertyDemoSeeder           registrations → properties/units → ownerships → agreement [R2]
→ ListingDemoSeeder            published listing on the demo unit        [R3]
→ AcquisitionDemoSeeder        inquiry → match run/matches → application [R4]
→ ViewingDemoSeeder            scheduled → completed + feedback          [R5]
→ LeaseDemoSeeder              draft → documents → dual signatures → active (+ schedules) [R6]
→ FinanceDemoSeeder            payments → allocations → deposit movements → fee → payout [R7]
→ MaintenanceDemoSeeder        request → updates → cost → resolved       [R8]
```

Rules: every seeder idempotent (`firstOrCreate` on natural keys), prerequisite-guarded (skips with a clear message when an upstream row is missing, like `BranchServiceAreaSeeder`), and wired into `DatabaseSeeder` in exactly this order. Demo identity numbers are synthetic and flow through the production encryption service. No real personal data, no fictional production records.

---

## 7. Key lifecycle explanations

### 7.1 Registration → Property → Unit → Listing
1. Owner (profile `active` + phone verified) creates a registration `draft` → `submitted`; branch derived from `branch_service_areas` for the registration's island.
2. Specialist reviews → `under_review` → `changes_requested` (owner edits, re-submit) or `approved`/`rejected` (reason recorded; history row per transition).
3. Approval transaction: create `properties` (code from sequence; island/local area copied; `branch_id` set) + first `property_units` (attributes from the form) + `property_ownerships` row (valid_from = approval date) + set `approved_property_id` → registration `approved`.
4. A listing is drafted per unit; publication requires property approved + ownership valid + unit `active`; `published_at` set; search surfaces only `published` + `available` listings.

### 7.2 Availability vs condition vs occupancy (the three-state rule)
- Unit `operational_status` = physical condition (staff-managed).
- Listing `availability_status` = offer state (`available` → `reserved` on application approval; `rented` **only** by lease activation; `under_maintenance` mirrors the unit when staff mark it).
- Occupancy = derived: an `active` lease on the unit. No stored occupancy flag exists anywhere.

### 7.3 Inquiry → Viewing → Application → Lease
1. Inquiry (portal or walk-in) → assigned → `in_progress` → `converted` (when it produces a viewing/application) or `closed`.
2. Viewing scheduled against a listing (property/unit snapshotted); escort assigned; completion requires escort + optional structured feedback (reasons pivot).
3. Application submitted on a listing (BR-33 one open per client per unit); review → `approved` marks the listing `reserved`.
4. Lease drafted from the application; manager approval (BR-52) → `awaiting_signatures`; document generated (version 1, hash); owner + client sign the same final version → `partially_signed` → `fully_signed_at` → activation transaction: `active` + listing `rented` + security deposit row + advance/first rent schedules.
5. Renewal: reminder deduped via `renewal_reminder_sent_at`; acceptance creates a successor lease (`renewed_from_lease_id`) with its own document chain; the old lease keeps its history (expired/terminated, never edited).

### 7.4 Rent → Payment → Allocation → Fee → Payout
1. Scheduler generates monthly `rent_schedules` per `payment_frequency`; amounts fixed at lease terms.
2. Payments arrive as immutable ledger rows (`receipt`); staff allocate across schedules (`payment_allocations`), partial payments legal; schedule settlement state is derived.
3. Refunds/reversals are new payment rows referencing the original; deposit movements never touch rent schedules.
4. Management fee per rent schedule computed from the **active agreement's** `fee_type/fee_value`, snapshotted onto `management_fees`.
5. Monthly payout per lease: items reference the exact payments/fees; header totals asserted; approval → paid; statement PDF stored via `file_items`.

### 7.5 Deposit lifecycle
`required_amount` at activation → `received` transactions (linked to payments) → `held` → deductions (reason + actor, never silent) → `refund`/`forfeited`; balance always derived from `deposit_transactions`.

### 7.6 Maintenance lifecycle
Reported (client with active lease / owner / staff) → triage (`assigned`) → `in_progress` (updates with visibility flags) → costs recorded+approved → `resolved` → `closed`; every transition logged (history + updates).

## 8. Tenancy and authorization design

| Layer | Mechanism | Applies to |
|---|---|---|
| Workspace | `ResolveWorkspace` 403 + `BelongsToWorkspace` scope + `workspace_id` FK CASCADE + composite FKs | every W table |
| DB workspace consistency | `UNIQUE(workspace_id, id)` anchors on: branches (done), identity_registry, owner_profiles, client_profiles, client_preferences, properties, property_units, property_registrations, property_listings, client_inquiries, match_runs, rental_applications, viewings, viewing_feedback, lease_documents, leases, rent_schedules, payments, security_deposits, management_fees, owner_payouts, maintenance_requests | children physically cannot cross workspaces |
| Branch | `branch_id` composite FKs; visibility via `BranchAccess::branchIdsFor` + `scopeVisibleTo` per model **[GATED UD-01]**; without UD-01, workspace-level scope only | listings, viewings, applications, leases, payments, payouts, maintenance, inquiries, properties |
| Role → permission | New Spatie permissions per module (seeded): `manage properties`, `verify properties`, `manage listings`, `manage inquiries`, `manage applications`, `manage viewings`, `manage leases`, `sign lease` (self), `manage payments`, `manage deposits`, `manage payouts`, `manage maintenance`, `view owner sensitive data` (exists), `view client sensitive data` (exists) | RoleAndPermissionSeeder extension |
| External parties | Owner/Client self-access = profile ownership (`profile.user_id`) + own-document signing + own dashboards; never staff routes; mediated chat only via participants | profiles, viewings feedback (owner_summary only), payouts (own), leases (own), maintenance (own-visible updates) |
| Field level | Sensitive payloads absent (not masked) without permission; masked accessors otherwise (§9) | profiles, registry, bank data |
| Deny by default | Every new route: permission + membership + module gate; isolation tests per module (Branch A vs B, cross-workspace 404, external-vs-staff) | all |

## 9. Sensitive-data design (implements AD-02/AD-05)

| Data | Storage | Blind index | Visibility | Reveal path |
|---|---|---|---|---|
| Identity document number | `identity_registry.id_number_encrypted` (dedicated `IDENTITY_ENCRYPTION_KEY`, never `APP_KEY`) | `id_hash` = HMAC-SHA256(document_type ‖ normalised, `IDENTITY_BLIND_INDEX_KEY`) | masked (`A••••••3F`) via accessor | permission `view owner/client sensitive data` or own; activity entry `sensitive_access` |
| Bank account number / payout notes | `owner_profiles.bank_account_number`, `payout_notes` — encrypted casts | none (no equality requirement) | masked last-4 in payout block | sensitive payload path (existing) |
| Hashes | never exposed, never searchable in UI, excluded from activity log and exports | — | — | — |
| Keys | env/secret store; rotation = re-encrypt batch job (dual-read window); pepper rotation = rebuild hashes from decrypted values; loss documented as unrecoverable for ciphertext, rebuildable for pepper | — | — | — |
| Normalisation | trim → uppercase → strip non-alphanumerics; empty ⇒ validation error | — | — | — |
| Boundaries | hash computed only in the identity service; decryption only in `IdentityVault`; plaintext never reaches logs/props/exceptions | — | — | — |

## 10. Historical-record preservation strategy

**FK action matrix (final state):**

| FK | Action | Rationale |
|---|---|---|
| any `workspace_id` → workspaces | CASCADE | kit convention; administrative removal removes the scope |
| `*_profiles.user_id` → users | RESTRICT | profiles/history outlive account changes; users are banned/anonymised |
| branch/profile/property/unit/listing/lease/payment references between business tables | RESTRICT | contractual and financial history is never cascade-deleted |
| `assigned_to`, `managed_by`, `reviewed_by`, `approved_by`, `processed_by` → users | SET NULL | current assignments dissolve; action evidence (`recorded_by`, `executing_staff`, `signer`, `created_by`) RESTRICTs |
| history/status tables → parents | CASCADE | pure children, worthless without parent |
| preference/media pivots | CASCADE both sides (pivot) / SET NULL for `file_item_id` | losing a file must not delete the record |
| `document_hash`, signed documents | immutable rows | re-generation = new version (§7.3) |
| `payments`, `deposit_transactions`, `payment_allocations` | append-only / soft-reversal | ledger integrity (NFR-D01) |

**Soft deletes:** profiles, properties, units only. Soft-deleted profiles are excluded from all surfaces and cannot start submissions; referenced rows keep working (RESTRICT). Erasure remains the separate controlled AD-07 workflow (U13/U16 unchanged). **Voiding** (rent schedules, fees, payouts) and **reversal** (payments, allocations) replace deletion everywhere else.

## 11. Controlled status vocabularies (blueprint §19 alignment)

| Entity | Values (blueprint §19 adopted) | Notes |
|---|---|---|
| Profiles | owner: `pending/active/suspended`; client: `pending/active/inactive/blocked` | blueprint §19 wording (`verified`/`rejected`) maps onto `active` + `verified_at`; docs corpus vocabulary kept where already implemented |
| Registration | `draft/submitted/under_review/changes_requested/approved/rejected/withdrawn` | exact |
| Listing publication | `draft/pending_approval/published/suspended/withdrawn/expired` | exact |
| Listing availability | `available/reserved/rented/under_maintenance/unavailable` | exact |
| Property/unit operational | `active/inactive/under_maintenance/retired` (unit: + `unavailable`) | **design addition** — blueprint left `operational_status` unenumerated |
| Viewing | `scheduled/confirmed/completed/cancelled/no_show/rescheduled` | docs' `requested` maps to `scheduled` |
| Application | `draft/submitted/under_review/additional_information_required/approved/rejected/withdrawn/converted_to_lease` | docs' `not_selected` maps to `rejected` (with reason) |
| Lease | `draft/awaiting_signatures/partially_signed/active/expiring/expired/terminated/cancelled` | docs' `pending_approval` maps to `approved_by/at` columns + status `awaiting_signatures` |
| Payments | no status column — `kind receipt/refund/reversal` (immutable ledger; §5.6) | blueprint §19 states become derived |
| Deposit | `pending/held/partially_refunded/refunded/forfeited` | design addition, consistent with §10.10 |
| Maintenance | `submitted/assigned/in_progress/awaiting_approval/on_hold/resolved/closed/cancelled` | exact |
| Payout | `calculated/approved/paid/void` | docs §7.3 |
| Inquiry | `new/assigned/in_progress/converted/closed` | blueprint §6.9 |
| Match | `suggested/contacted/dismissed/converted` | docs §5.6 |

## 12. Blueprint catalogue → final schema (omission-proof mapping)

| Blueprint § | Blueprint table(s) | Final disposition |
|---|---|---|
| §2.1–2.2 | branches, branch_user | existing (ER) |
| §2.3 staff_profiles | — | NR (§4.A) |
| §2.4 branch_operating_hours | — | NR |
| §2.5 branch_service_areas | existing (ER) |
| §3.1–3.4 countries/atolls/islands/local_areas | existing (ER) |
| §4.1 identity_registry | NEW 2.2.1 |
| §4.2–4.3 owner/client_profiles | REBUILT 2.2.2–2.2.3 |
| §4.4–4.8 profile_addresses/contacts/verifications(+docs)/status_history | NR (§4.B) |
| §5.1 property_types | NEW 2.1.2 |
| §5.2–5.4 property_registrations(+documents/history) | NEW 2.3.3–2.3.4 (documents → file_items) |
| §5.5–5.7 properties / property_units / property_ownerships | NEW 2.3.1 / 2.3.2 / 2.3.5 |
| §5.8–5.9 management_agreements(+parties) | NEW 2.3.6 (parties pivot deferred) |
| §5.10–5.12 amenities ×3 | NR (§4.C) |
| §5.13 property_media | NEW 2.3.7 |
| §5.14 property_documents | NR (file_items) |
| §5.15 property_branch_assignments | NR |
| §6.1–6.3 property_listings(+media/status_history) | NEW 2.4.1–2.4.2 (listing media → property media/file_items) |
| §6.4–6.7 client_preferences + preferred islands/types/amenities | NEW 2.2.4–2.2.7 (amenity pivot NR; local-area pivot added) |
| §6.8 saved_properties | NR (U14) |
| §6.9–6.10 property_inquiries(+history) | NEW 2.5.1–2.5.2 as `client_inquiries` |
| §6.11 property_matches | NEW 2.5.4 (+ `match_runs` 2.5.3 per approved scope) |
| §7.1–7.5 viewings/feedback categories/feedback/status history/dashboard | NEW 2.6.1–2.6.4 (dashboard derived) |
| §8.1–8.4 rental_applications(+documents/reviews/history) | NEW 2.5.5–2.5.6 (documents → file_items; reviews NR) |
| §9.1–9.6 leases/parties/documents/signatures/status_history/renewals | NEW 2.7.1–2.7.5 (renewals NR — successor-lease chain) |
| §10.1 payment_methods | NR (string enum) |
| §10.2 rent_charges | NEW 2.8.1 as `rent_schedules` |
| §10.3–10.4 invoices(+items) | NR (§4.G) |
| §10.5 payments | NEW 2.8.2 (immutable) |
| §10.6 payment_allocations | NEW 2.8.3 |
| §10.7 payment_status_history | NR (immutable) |
| §10.8 receipts | merged → `payments.receipt_number` |
| §10.9 refunds | merged → payment `kind=refund/reversal` + deposit transactions |
| §10.10–10.11 security_deposits / deposit_transactions | NEW 2.8.4–2.8.5 |
| §11.1 owner_payout_accounts | NR (owner_profiles payout block) |
| §11.2 management_fee_records | NEW 2.8.6 as `management_fees` |
| §11.3–11.4 owner_statements(+items) | merged → owner_payouts/items 2.8.7–2.8.8 |
| §11.5–11.6 owner_payouts(+status_history) | NEW 2.8.7 / 2.8.9 |
| §12.1 maintenance_categories | NR (string enum) |
| §12.2–12.6 maintenance_requests/updates/documents/costs/status_history | NEW 2.9.1–2.9.4 (documents → file_items) |
| §13.1 conversations | EXTENDED 2.10.1 (reuse mandate) |
| §13.2 communication_preferences | NR (existing infra) |
| §13.3 notification_delivery_logs | NEW 2.10.2 |
| §13.4 scheduled_notifications | NR (scheduler + dedupe columns) |
| §14.1–14.2 audit_events / record_access_logs | NR (existing activity log; sensitive-access entries) |
| §15.1 workspace_sequences | NEW 2.1.1 |
| §15.2 workspace_settings | NR (app_settings + config) |
| — (task addition) match_runs | NEW 2.5.3 |

**Count check:** 46 new tables (2.1.1–2.10.2 excluding the conversations extension and the two rebuilds) + 2 rebuilds + 1 extension = the reconciliation §4 totals.

## 13. Profile rebuild migration set (R1) — carried from the approved precursor

The R1 migrations 4–8 (§5) implement precursor M4–M8 exactly: SQLite copy-swap rebuilds (final shape → copy → swap → drop, with `down()`), PostgreSQL plain ALTERs; workspace attribution from `model_has_roles.team_id` (duplicate per workspace where the role is held multiple times; quarantine + report otherwise); identity backfill (normalise → HMAC → find-or-create → encrypt → link; bank-field encryption in place); finalisation drops `owner_profiles.id_type/id_number/id_expiry_date` only after validations V1–V6 pass (every registry row decrypts; recomputed HMAC matches 100%; no duplicate `(workspace_id, document_type, id_hash)`; same-workspace links; bank values decrypt; no plaintext remains). Execution precondition: U17 (owner confirms database state). Full detail: `FINAL-SCHEMA-DESIGN.md` §13 — unchanged except the removal of the districts steps (superseded by geography) and the addition of the preference backfill (migration 13).

---

*End of schema specification. Implementation proceeded per the approved phase plan (now recorded as the phase logs, `docs/phases/*/PHASE-LOG.md`), phase by phase, under the project's test-first protocol.*
