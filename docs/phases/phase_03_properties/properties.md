# properties.md — Property foundation (Phase R2, HOUSING_4_RAAJJE)

**Status:** implemented (branch `phase03-r2-property-foundation`, test-first checkpoint `1894d24`, implementation `0f5d8b1`, quality pass `b12adb6`)
**Implements:** FR-12..14 shape per the approved design (ST-01 workflow), BR-07 (archived branches), BR-14 (phone-verified gate), BR-20 (branch derivation), U5 (no universal commission), the three-state separation (condition ≠ availability ≠ occupancy)
**Companion:** `PHASE-LOG.md` (evidence + deviations) · `FINAL-INTEGRATED-SCHEMA.md` §2.1.1, §2.3.1–2.3.7, §13 (approved design)

---

## 1. What this phase built

R2 is the property-management foundation of the master schema: the submission → review → conversion pipeline, the approved physical records, and the reference infrastructure every later phase consumes.

| Table | Disposition | Purpose |
|---|---|---|
| `workspace_sequences` | NEW (W) | Race-free per-workspace reference allocation (`H4R-ML-00012` style); `UNIQUE(workspace_id, sequence_type)` |
| `properties` | NEW (W+B, anchor, soft delete) | Approved physical record — **no owner column**; ownership is history |
| `property_units` | NEW (W+B, anchor, soft delete) | Rentable units; condition axis only |
| `property_registrations` | NEW (W, anchor) | The owner's submission (ST-01); `UNIQUE(approved_property_id)` — one conversion |
| `property_registration_history` | NEW (W) | Append-only status walk |
| `property_ownerships` | NEW (W) | Dated multi-owner history; superseded rows kept forever |
| `property_management_agreements` | NEW (W, anchor) | The mandate; **fee-rule source** for R7 |
| `property_media` | NEW (W) | Gallery metadata over `file_items` (files never duplicated) |

## 2. Job story

> When a property owner submits an apartment for management, the system must let them fill and submit a registration form, derive the serving branch from the seeded coverage, let an authorised specialist review it, and — on approval — create the property, its first unit and the initial ownership record atomically, with every step preserved in history.

## 3. Data dictionary §4 (rewritten to the units model)

This section is the authoritative data-dictionary content for the property-foundation tables (the corpus data-dictionary §4 supersedes the blueprint's single-owner model).

### 3.1 `workspace_sequences`
`id` PK · `workspace_id` FK→workspaces CASCADE · `sequence_type` enum(`property|listing|inquiry|application|viewing|lease|payment|deposit|payout`) · `prefix` varchar(20) NULL · `current_value` unsigned bigint default 0 (monotonic, never decremented, gaps acceptable) · `reset_period` varchar(20) NULL (reserved). **Keys:** `UNIQUE(workspace_id, sequence_type)`.

### 3.2 `properties`
`id` PK · `workspace_id` FK→workspaces CASCADE · `property_code` varchar(40) — `UNIQUE(workspace_id, property_code)`, allocated from the sequence · `property_type_id` FK→property_types RESTRICT · `name` varchar(180) · `description` text NULL · `island_id` FK→islands RESTRICT · `local_area_id` FK→local_areas RESTRICT NULL · `house_name`/`plot_name`/`goalhi` varchar(150) NULL (Maldivian address) · `address_line` text NULL · `latitude`/`longitude` decimal(10,7) NULL · `year_built`/`total_floors` smallint NULL · `operational_status` enum(`active|inactive|under_maintenance|retired`) default `active` · `branch_id` unsigned bigint — **composite FK (workspace_id, branch_id) → branches RESTRICT**, derived at approval (BR-20), staff-adjustable · `created_by_user_id` FK→users RESTRICT · `updated_by_user_id` FK→users SET NULL · `deleted_at` (soft). **Keys:** anchor `UNIQUE(workspace_id, id)`. **Indexes:** (workspace_id, island_id), (workspace_id, operational_status), (workspace_id, branch_id). **Invariant:** created only from an approved registration (or seeded); RESTRICTed while units/ownerships reference it.

### 3.3 `property_units`
`id` PK · `workspace_id` FK→workspaces CASCADE · `property_id` unsigned bigint — **composite FK (workspace_id, property_id) → properties RESTRICT** · `unit_code` varchar(50) — `UNIQUE(workspace_id, property_id, unit_code)` · `floor_number` smallint NULL · `bedrooms` smallint NOT NULL (≥ 1 app rule) · `bathrooms` decimal(3,1) NULL · `area_sqm` decimal(10,2) NULL · `furnished_status` enum(`unfurnished|semi_furnished|furnished`) · `operational_status` enum(`active|under_maintenance|unavailable|retired`) default `active` — the unit's **condition** · `deleted_at` (soft). **Indexes:** (workspace_id, operational_status), (workspace_id, bedrooms). **Invariants:** occupancy is DERIVED from the active lease (R6) and never stored; listing availability lives on `property_listings` (R3); a standalone apartment = one property with exactly one unit.

### 3.4 `property_registrations`
`id` PK · `workspace_id` FK→workspaces CASCADE · `owner_profile_id` unsigned bigint — **composite FK → owner_profiles RESTRICT** (submitter) · `branch_id` unsigned bigint NULL — **composite FK → branches RESTRICT**, derived at submission (BR-20), staff-adjustable · `assigned_to_user_id` FK→users SET NULL · `property_type_id` FK→property_types RESTRICT · `proposed_name` varchar(180) NULL · `house_name`/`plot_name`/`goalhi` varchar(150) NULL · `island_id` FK→islands RESTRICT · `local_area_id` FK→local_areas RESTRICT NULL · `address_details` text NULL · `room_count` smallint (> 0) · `bathroom_count` decimal(3,1) NULL · `furnished_status` enum · `target_monthly_rent` decimal(12,2) (≥ 0) · `currency_code` char(3) default `MVR` · `owner_verified_phone` varchar(30) NULL · `status` enum(`draft|submitted|under_review|changes_requested|approved|rejected|withdrawn`) default `draft` · `submitted_at`/`reviewed_at` timestamp NULL · `reviewed_by_user_id` FK→users SET NULL · `rejection_reason` text NULL · `approved_property_id` unsigned bigint NULL — **composite FK → properties RESTRICT, `UNIQUE(approved_property_id)`**. **Indexes:** (workspace_id, status, submitted_at), (workspace_id, assigned_to_user_id).

### 3.5 `property_registration_history`
`id` PK · `workspace_id` FK→workspaces CASCADE · `registration_id` FK→property_registrations CASCADE · `old_status` varchar(30) NULL · `new_status` varchar(30) NOT NULL · `changed_by_user_id` FK→users SET NULL · `remarks` text NULL (rejection reasons / change requests) · `created_at` (append-only; no updates).

### 3.6 `property_ownerships`
`id` PK · `workspace_id` FK→workspaces CASCADE · `property_id` unsigned bigint — **composite FK → properties RESTRICT** · `owner_profile_id` unsigned bigint — **composite FK → owner_profiles RESTRICT** · `ownership_percentage` decimal(5,2) NULL — NULL = undivided; when supplied > 0 and ≤ 100 (pg CHECK / SQLite triggers) · `valid_from` date NOT NULL · `valid_until` date NULL (NULL = current; > valid_from, enforced) · `ownership_reference` varchar(100) NULL (deed/registrar) · `verification_status` enum(`unverified|verified|rejected`) default `unverified` · `recorded_by_user_id` FK→users RESTRICT. **Indexes:** (workspace_id, property_id, valid_from), (workspace_id, owner_profile_id). **Invariants:** active shares per property sum ≤ 100 % (service); superseded rows are closed (`valid_until` stamped), never deleted.

### 3.7 `property_management_agreements`
`id` PK · `workspace_id` FK→workspaces CASCADE · `property_id` unsigned bigint — **composite FK → properties RESTRICT** · `owner_profile_id` unsigned bigint — **composite FK → owner_profiles RESTRICT** (mandating owner; multi-party mandates = additive pivot if ever required) · `agreement_reference` varchar(60) — `UNIQUE(workspace_id, agreement_reference)` · `status` enum(`draft|active|terminated|expired`) default `draft` · `effective_from` date NOT NULL · `effective_until` date NULL · `management_scope` text NULL · `fee_type` enum(`percentage|fixed_amount`) NULL · `fee_value` decimal(12,2) NULL · `signed_at` timestamp NULL · `created_by_user_id` FK→users RESTRICT. **Indexes:** (workspace_id, property_id, status). **Invariant:** effective ranges for one property never overlap (service rule); starting a new active mandate expires the previous one; R7's fee calculator snapshots the ACTIVE agreement's terms (U5 — no universal rate).

### 3.8 `property_media`
`id` PK · `workspace_id` FK→workspaces CASCADE · `property_id` unsigned bigint — **composite FK → properties CASCADE** (presentation metadata dies with the property) · `file_item_id` FK→file_items SET NULL (file removal keeps the row historical) · `caption` varchar(255) NULL · `display_order` smallint default 0 · `is_primary` boolean default false — **partial `UNIQUE(property_id) WHERE is_primary`** + friendly 422. **Index:** (workspace_id, property_id, display_order).

## 4. ST-01 — the registration lifecycle (as implemented)

```mermaid
stateDiagram-v2
    [*] --> draft
    draft --> submitted: owner submits (BR-14)
    changes_requested --> submitted: owner resubmits (BR-14 re-checked)
    submitted --> under_review: specialist takes it
    under_review --> approved: approve (conversion transaction)
    under_review --> rejected: reject (reason required)
    under_review --> changes_requested: request changes
    draft --> withdrawn: owner withdraws
    submitted --> withdrawn: owner withdraws
    under_review --> withdrawn: owner withdraws
    changes_requested --> withdrawn: owner withdraws
    approved --> [*]
    rejected --> [*]
    withdrawn --> [*]
```

**Approval transaction (single conversion point):** inside one DB transaction — property created (code from `ReferenceAllocator`, island/local area/address copied, branch established, `created_by` = approver) → first unit `A-1` (attributes from the form) → ownership row (submitter, 100 %, `valid_from` = approval date) → `approved_property_id` stamped (UNIQUE) → history row. Any failure rolls the entire walk back (proven by the duplicate-code sabotage test, including the burned sequence value).

**BR-14 gate** (`assertOwnerSubmissionEligible`): the owner profile must exist, be `active`, have `phone_verified_at` set, and not be soft-deleted — checked on every submit/resubmit, not just the first.

**BR-20** (`BranchResolver`): coverage rows in `branch_service_areas` decide the serving branch; one active covering branch is deterministic; several surface `candidates()` for staff adjustment; a staff-chosen branch is accepted only if it actively covers the island (archived branches refused — BR-07).

## 5. Reference allocation

`ReferenceAllocator::allocate(workspace, type, prefix)` → lazy counter row (unique-violation retry, `MAX_ATTEMPTS = 5`) → one atomic `UPDATE … SET current_value = current_value + 1` → composed zero-padded reference. Prefix scheme from `config/properties.php`: `H4R-` + branch segment (`male→ML`, `hulhumale→HM`, `villingili→VL`, fallback = uppercased first 2 slug chars) + `-`. The allocator joins the consumer transaction: a rolled-back approval re-issues its value (no phantom burns); gaps are otherwise acceptable; the counter is never decremented. Later phases register `listing`, `inquiry`, `application`, `viewing`, `lease`, `payment`, `deposit`, `payout` counters on the same infrastructure.

## 6. Authorization model

| Surface | Owner (self-service) | Receptionist | Staff / Specialist | Branch Manager | Admin |
|---|---|---|---|---|---|
| Registrations list/detail | own only | `view properties` | `view properties` | `view properties` | all |
| Create/submit/withdraw registration | own (identity-based) | — | `manage properties` | `manage properties` | all |
| Review/approve/reject/request-changes | — | — | `verify properties` | `verify properties` | all |
| Properties list/detail | own (via ownership) | `view properties` | `view properties` | `view properties` | all |
| Property/unit/media mutations | — | — | `manage properties` | `manage properties` | all |
| Operational status / soft delete | — | — | `manage properties` | `manage properties` | all |

Isolation: every query is workspace-scoped (`BelongsToWorkspace`), route-model rows 404 by their own `workspace_id` (assertBelongs pattern), composite FKs make cross-workspace references physically impossible. **UD-01 (branch-level visibility) stays gated** — workspace-scoped only, recorded deviation R2-D1.

Owner self-service is identity-based: the controller matches the actor's workspace-scoped `owner_profile` to the registration's `owner_profile_id` — no property permission is involved, mirroring R1's profile self-service.

## 7. Seeded dataset (PropertyDemoSeeder)

- **Villa Sanddrift** — draft (Malé, half-filled form)
- **Kamadhoo Residence** — submitted (Hulhumalé; branch derived via BR-20)
- **Reef View Flat** — approved via the real lifecycle walk → `H4R-ML-00001`, single-unit Malé apartment; 60/40 co-ownership (owner A 60 % verified deed, owner B 40 % unverified — the D6/D7 pending-profile case); percentage management agreement (7.5 %, `AGR-2026-0001`); 3 gallery rows
- **Lotus Court** — approved via the real lifecycle walk → `H4R-HM-00002`, 3-unit Hulhumalé building (A-1 from approval + A-2/B-1 added post-approval)

Idempotent (firstOrCreate + status-driven lifecycle advances), prerequisite-guarded, synthetic data only.

## 8. Blueprint deviation register (for owner review)

See `PHASE-LOG.md` §7 — R2-D1 (UD-01 fallback), R2-D2 (terminal approved registration), R2-D3 (approved_property_id RESTRICT), R2-D4 (rebuild wave re-expression), R2-D5 (SQLite ownership triggers), R2-D6 (pending co-owner), plus the carried R1 register. Amenities (`property_amenities` + pivots) and `property_documents` remain **NR** per the approved reconciliation (documents ride `file_items` via the FileOwner contract).
