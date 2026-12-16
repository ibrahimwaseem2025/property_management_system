# Assignment Report C — Relational Schema

**Deliverable:** C. Relational Schema
**System:** HOUSING_4_RAAJJE
**Date:** 2026-12-16
**Database:** PostgreSQL 17 in deployment; SQLite in automated tests. Schema is defined by Laravel migrations.

**Notation:** Crow's Foot entity-relationship diagram (Mermaid `erDiagram`) plus key tables. `PK` = primary key, `FK` = foreign key, `UK` = unique key.

---

## 1. Scope

The diagram and key tables cover the implemented **housing business schema**: workspaces, users, branches, geography, profiles, properties and listings. The generic file table is shown where business entities depend on it. Platform tables that do not participate in business relationships (sessions, cache, jobs, permissions internals, email settings) are listed in §5 without relationships.

Planned R4–R8 entities are summarised in §6. They are not part of the current relational schema.

---

## 2. Relational diagram (implemented business schema)

```mermaid
erDiagram
    WORKSPACES ||--o{ BRANCHES : "has 1..*"
    WORKSPACES ||--o{ WORKSPACE_USER : "has members"
    USERS ||--o{ WORKSPACE_USER : "belongs to"
    WORKSPACES ||--o{ BRANCH_USER : "through branch"
    USERS ||--o{ BRANCH_USER : "assigned to"
    BRANCHES ||--o{ BRANCH_USER : "has staff"
    USERS ||--o| BRANCHES : "manages"
    BRANCHES ||--o{ BRANCH_SERVICE_AREAS : "covers"
    ISLANDS ||--o{ BRANCH_SERVICE_AREAS : "covered by"
    ATOLLS ||--o{ ISLANDS : "contains"
    ISLANDS ||--o{ LOCAL_AREAS : "contains"
    COUNTRIES ||--o{ IDENTITY_REGISTRY : "issues"
    COUNTRIES ||--o{ CLIENT_PROFILES : "nationality"
    WORKSPACES ||--o{ IDENTITY_REGISTRY : "scopes"
    WORKSPACES ||--o{ OWNER_PROFILES : "scopes"
    WORKSPACES ||--o{ CLIENT_PROFILES : "scopes"
    USERS ||--o{ OWNER_PROFILES : "has owner profile"
    USERS ||--o{ CLIENT_PROFILES : "has client profile"
    BRANCHES ||--o{ OWNER_PROFILES : "serves"
    BRANCHES ||--o{ CLIENT_PROFILES : "serves"
    IDENTITY_REGISTRY |o--o| OWNER_PROFILES : "identifies"
    IDENTITY_REGISTRY |o--o| CLIENT_PROFILES : "identifies"
    CLIENT_PROFILES ||--o{ CLIENT_PREFERENCES : "has"
    CLIENT_PROFILES ||--o{ CLIENT_PREFERRED_ISLANDS : "prefers"
    ISLANDS ||--o{ CLIENT_PREFERRED_ISLANDS : "preferred in"
    CLIENT_PROFILES ||--o{ CLIENT_PREFERRED_LOCAL_AREAS : "prefers"
    LOCAL_AREAS ||--o{ CLIENT_PREFERRED_LOCAL_AREAS : "preferred in"
    CLIENT_PROFILES ||--o{ CLIENT_PREFERRED_PROPERTY_TYPES : "prefers"
    PROPERTY_TYPES ||--o{ CLIENT_PREFERRED_PROPERTY_TYPES : "preferred type"
    WORKSPACES ||--o{ PROPERTY_REGISTRATIONS : "scopes"
    OWNER_PROFILES ||--o{ PROPERTY_REGISTRATIONS : "submits"
    BRANCHES |o--o{ PROPERTY_REGISTRATIONS : "serves"
    PROPERTY_TYPES ||--o{ PROPERTY_REGISTRATIONS : "classifies"
    ISLANDS ||--o{ PROPERTY_REGISTRATIONS : "located on"
    LOCAL_AREAS |o--o{ PROPERTY_REGISTRATIONS : "located in"
    USERS |o--o{ PROPERTY_REGISTRATIONS : "assigned or reviewed"
    PROPERTY_REGISTRATIONS ||--o{ PROPERTY_REGISTRATION_HISTORY : "records status"
    PROPERTY_REGISTRATIONS |o--o| PROPERTIES : "converts to"
    WORKSPACES ||--o{ PROPERTIES : "scopes"
    PROPERTY_TYPES ||--o{ PROPERTIES : "classifies"
    ISLANDS ||--o{ PROPERTIES : "located on"
    LOCAL_AREAS |o--o{ PROPERTIES : "located in"
    BRANCHES ||--o{ PROPERTIES : "serves"
    PROPERTIES ||--o{ PROPERTY_UNITS : "has"
    PROPERTIES ||--o{ PROPERTY_OWNERSHIPS : "owned through"
    OWNER_PROFILES ||--o{ PROPERTY_OWNERSHIPS : "holds"
    USERS ||--o{ PROPERTY_OWNERSHIPS : "records"
    PROPERTIES ||--o{ PROPERTY_MANAGEMENT_AGREEMENTS : "mandated by"
    OWNER_PROFILES ||--o{ PROPERTY_MANAGEMENT_AGREEMENTS : "mandates"
    PROPERTIES ||--o{ PROPERTY_MEDIA : "has gallery"
    FILE_ITEMS |o--o{ PROPERTY_MEDIA : "backed by"
    PROPERTIES ||--o{ PROPERTY_LISTINGS : "advertised through"
    PROPERTY_UNITS ||--o{ PROPERTY_LISTINGS : "offered as"
    OWNER_PROFILES ||--o{ PROPERTY_LISTINGS : "offered by"
    BRANCHES ||--o{ PROPERTY_LISTINGS : "serves"
    USERS ||--o{ PROPERTY_LISTINGS : "creates or approves"
    PROPERTY_LISTINGS ||--o{ LISTING_STATUS_HISTORY : "records status"
    WORKSPACES ||--o{ WORKSPACE_SEQUENCES : "allocates references"

    WORKSPACES {
        bigint id PK
        string slug UK
        string name
        string status
    }
    USERS {
        bigint id PK
        uuid public_id UK
        string email UK
        boolean is_super_admin
    }
    BRANCHES {
        bigint id PK
        bigint workspace_id FK
        string name
        string slug
        boolean is_active
        bigint manager_id FK
    }
    BRANCH_USER {
        bigint branch_id PK,FK
        bigint user_id PK,FK
    }
    BRANCH_SERVICE_AREAS {
        bigint id PK
        bigint workspace_id FK
        bigint branch_id FK
        bigint island_id FK
    }
    ISLANDS {
        bigint id PK
        bigint atoll_id FK
        string name
        boolean is_active
    }
    LOCAL_AREAS {
        bigint id PK
        bigint island_id FK
        string name
    }
    IDENTITY_REGISTRY {
        bigint id PK
        bigint workspace_id FK
        string document_type
        text id_number_encrypted
        char id_hash
        bigint issuing_country_id FK
    }
    OWNER_PROFILES {
        bigint id PK
        bigint workspace_id FK
        bigint user_id FK
        bigint branch_id FK
        bigint identity_registry_id FK
        string status
        timestamp phone_verified_at
    }
    CLIENT_PROFILES {
        bigint id PK
        bigint workspace_id FK
        bigint user_id FK
        bigint branch_id FK
        bigint identity_registry_id FK
        string status
    }
    CLIENT_PREFERENCES {
        bigint id PK
        bigint workspace_id FK
        bigint client_profile_id FK
        boolean is_default
    }
    PROPERTY_REGISTRATIONS {
        bigint id PK
        bigint workspace_id FK
        bigint owner_profile_id FK
        bigint branch_id FK
        bigint property_type_id FK
        bigint island_id FK
        string status
        bigint approved_property_id FK
    }
    PROPERTIES {
        bigint id PK
        bigint workspace_id FK
        string property_code
        bigint property_type_id FK
        bigint island_id FK
        bigint branch_id FK
        string operational_status
    }
    PROPERTY_UNITS {
        bigint id PK
        bigint workspace_id FK
        bigint property_id FK
        string unit_code
        smallint bedrooms
        string operational_status
    }
    PROPERTY_OWNERSHIPS {
        bigint id PK
        bigint workspace_id FK
        bigint property_id FK
        bigint owner_profile_id FK
        decimal ownership_percentage
        date valid_from
        date valid_until
    }
    PROPERTY_MANAGEMENT_AGREEMENTS {
        bigint id PK
        bigint workspace_id FK
        bigint property_id FK
        bigint owner_profile_id FK
        string status
        string fee_type
        decimal fee_value
    }
    PROPERTY_LISTINGS {
        bigint id PK
        bigint workspace_id FK
        bigint property_id FK
        bigint property_unit_id FK
        bigint owner_profile_id FK
        bigint branch_id FK
        string listing_reference UK
        decimal monthly_rent
        string publication_status
        string availability_status
    }
    LISTING_STATUS_HISTORY {
        bigint id PK
        bigint workspace_id FK
        bigint listing_id FK
        string old_status
        string new_status
        timestamp created_at
    }
```

*Note:* `property_types` is a **global** table with no `workspace_id`; it is related to `properties`, `property_registrations` and `client_preferred_property_types`. The diagram shows it via those relationships. Geography tables (`countries`, `atolls`, `islands`, `local_areas`) are also global reference tables.

---

## 3. Key and constraint register

### 3.1 Workspace-safe composite foreign keys (implemented pattern)

A parent that can be referenced from workspace-scoped children carries an anchor `UNIQUE(workspace_id, id)`. Children reference `(workspace_id, parent_id)`. This prevents a row in workspace A from referencing a row in workspace B.

| Child table | Composite FK column | Parent table | On delete |
|---|---|---|---|
| `branch_service_areas` | `(workspace_id, branch_id)` | `branches(workspace_id, id)` | CASCADE |
| `owner_profiles` | `(workspace_id, branch_id)` | `branches(workspace_id, id)` | RESTRICT |
| `owner_profiles` | `(workspace_id, identity_registry_id)` | `identity_registry(workspace_id, id)` | RESTRICT |
| `client_profiles` | `(workspace_id, branch_id)` | `branches(workspace_id, id)` | RESTRICT |
| `client_profiles` | `(workspace_id, identity_registry_id)` | `identity_registry(workspace_id, id)` | RESTRICT |
| `client_preferences` | `(workspace_id, client_profile_id)` | `client_profiles(workspace_id, id)` | CASCADE |
| `properties` | `(workspace_id, branch_id)` | `branches(workspace_id, id)` | RESTRICT |
| `property_units` | `(workspace_id, property_id)` | `properties(workspace_id, id)` | RESTRICT |
| `property_registrations` | `(workspace_id, owner_profile_id)` | `owner_profiles(workspace_id, id)` | RESTRICT |
| `property_registrations` | `(workspace_id, branch_id)` | `branches(workspace_id, id)` | RESTRICT |
| `property_registrations` | `(workspace_id, approved_property_id)` | `properties(workspace_id, id)` | RESTRICT |
| `property_ownerships` | `(workspace_id, property_id)` | `properties(workspace_id, id)` | RESTRICT |
| `property_ownerships` | `(workspace_id, owner_profile_id)` | `owner_profiles(workspace_id, id)` | RESTRICT |
| `property_management_agreements` | `(workspace_id, property_id)` | `properties(workspace_id, id)` | RESTRICT |
| `property_management_agreements` | `(workspace_id, owner_profile_id)` | `owner_profiles(workspace_id, id)` | RESTRICT |
| `property_media` | `(workspace_id, property_id)` | `properties(workspace_id, id)` | CASCADE |
| `property_listings` | `(workspace_id, property_id)` | `properties(workspace_id, id)` | RESTRICT |
| `property_listings` | `(workspace_id, property_unit_id)` | `property_units(workspace_id, id)` | RESTRICT |
| `property_listings` | `(workspace_id, owner_profile_id)` | `owner_profiles(workspace_id, id)` | RESTRICT |
| `property_listings` | `(workspace_id, branch_id)` | `branches(workspace_id, id)` | RESTRICT |
| `listing_status_history` | `(workspace_id, listing_id)` | `property_listings(workspace_id, id)` | CASCADE |

`property_registration_history` has a simple `registration_id` FK CASCADE plus a `workspace_id` column. `client_preferred_*` pivots use simple FKs to profile/reference tables with CASCADE.

### 3.2 Unique keys (business-relevant)

| Table | Unique constraint | Purpose |
|---|---|---|
| `branches` | `(workspace_id, id)` anchor, `(workspace_id, name)`, `(workspace_id, slug)` | identity and stable URL; no duplicate names |
| `branch_service_areas` | `(workspace_id, branch_id, island_id)` | one coverage row per branch and island |
| `identity_registry` | `(workspace_id, id)`, `(workspace_id, document_type, id_hash)` | workspace anchor; duplicate identity detection |
| `owner_profiles` | `(workspace_id, id)`, `(workspace_id, user_id)`, `identity_registry_id` | one owner profile per user per workspace; one owner profile per identity row |
| `client_profiles` | `(workspace_id, id)`, `(workspace_id, user_id)`, `identity_registry_id` | one client profile per user per workspace; one client profile per identity row |
| `client_preferences` | partial unique `client_profile_id WHERE is_default = 1` | only one default preference row per client |
| `client_preferred_islands` | PK `(client_profile_id, island_id)` | no duplicate preference |
| `client_preferred_local_areas` | PK `(client_profile_id, local_area_id)` | no duplicate preference |
| `client_preferred_property_types` | PK `(client_profile_id, property_type_id)` | no duplicate preference |
| `property_types` | `code` | stable vocabulary key |
| `workspace_sequences` | `(workspace_id, sequence_type)` | one counter per type per workspace |
| `properties` | `(workspace_id, id)`, `(workspace_id, property_code)` | anchor; unique property reference |
| `property_units` | `(workspace_id, id)`, `(workspace_id, property_id, unit_code)` | anchor; unit code unique inside property |
| `property_registrations` | `(workspace_id, id)`, `approved_property_id` | anchor; one registration per approved property and one conversion per registration |
| `property_management_agreements` | `(workspace_id, id)`, `(workspace_id, agreement_reference)` | anchor; unique agreement reference |
| `property_media` | `(workspace_id, id)`, partial unique one primary per property | anchor; single primary gallery image |
| `property_listings` | `(workspace_id, id)`, `(workspace_id, listing_reference)` | anchor; unique listing reference |
| `listing_status_history` | `(workspace_id, id)` | anchor |
| `property_ownerships` | `(workspace_id, id)` | anchor |
| `property_registration_history` | none beyond PK | append-only log |

### 3.3 Partial unique indexes and database-level checks

| Object | Definition | Engines |
|---|---|---|
| `client_preferences_one_default_per_client` | unique on `client_profile_id` where `is_default = 1` | SQLite and PostgreSQL |
| `property_media` primary image | unique on `property_id` where `is_primary = true` (one primary per property) | SQLite and PostgreSQL |
| `property_ownerships` percentage and date checks | percentage null or > 0 and ≤ 100; `valid_until` null or > `valid_from` | PostgreSQL CHECK; SQLite triggers |
| `weeks`/status constraints | no database CHECK on status columns; enforced by enums and services | application layer |

(A future BR-54 partial unique "one live lease per unit" is planned R6, not implemented.)

### 3.4 Delete behaviour summary (implemented)

- Workspace deletion cascades to its branches, service areas, profiles, preferences, sequences, properties, units, registrations, history, ownerships, agreements, media, listings and listing history.
- Reference data (`countries`, `atolls`, `islands`, `local_areas`, `property_types`) is RESTRICT from business rows to protect references.
- Business records are RESTRICTed between each other so history is not lost: property owned, registered, listed or agreed is restricted; owner profile referenced by property data is restricted.
- `property_registration_history` and `listing_status_history` cascade with their parent.
- `file_item` reference in `property_media` is SET NULL (gallery row survives file removal).
- `users` referenced by profiles use RESTRICT; admin/audit columns use SET NULL where the actor is optional.
- Profiles, properties and property units use soft delete (`deleted_at`); listings, registrations, ownerships, agreements and histories are not soft-deleted.

---

## 4. Relational schema catalogue (implemented business tables)

| Table | Primary key | Main foreign keys | Workspace-scoped |
|---|---|---|---|
| `workspaces` | `id` | — | root |
| `users` | `id` | — | platform |
| `workspace_user` | composite (`workspace_id`, `user_id`) or id per migration | workspace, user | membership |
| `branches` | `id` | `workspace_id`, `manager_id` | yes |
| `branch_user` | `(branch_id, user_id)` | branch, user | through branch |
| `branch_service_areas` | `id` | workspace, branch, island | yes |
| `countries`, `atolls`, `islands`, `local_areas` | `id` | geography chain | no (global) |
| `property_types` | `id` | — | no (global) |
| `identity_registry` | `id` | workspace, issuing_country, created_by | yes |
| `owner_profiles` | `id` | workspace, user, branch, identity registry, verifier | yes |
| `client_profiles` | `id` | workspace, user, branch, identity registry, manager, verifier, nationality country | yes |
| `client_preferences` | `id` | workspace, client profile | yes |
| `client_preferred_islands` | `(client_profile_id, island_id)` | client profile, island | through profile |
| `client_preferred_local_areas` | `(client_profile_id, local_area_id)` | client profile, local area | through profile |
| `client_preferred_property_types` | `(client_profile_id, property_type_id)` | client profile, property type | through profile |
| `workspace_sequences` | `id` | workspace | yes |
| `properties` | `id` | workspace, property type, island, local area, branch, created_by, updated_by | yes |
| `property_units` | `id` | workspace, property | yes |
| `property_registrations` | `id` | workspace, owner profile, branch, assigned user, property type, island, local area, reviewer, approved property | yes |
| `property_registration_history` | `id` | workspace, registration, changed_by user | yes |
| `property_ownerships` | `id` | workspace, property, owner profile, recorded_by user | yes |
| `property_management_agreements` | `id` | workspace, property, owner profile, created_by user | yes |
| `property_media` | `id` | workspace, property, file_item | yes |
| `property_listings` | `id` | workspace, property, unit, owner profile, branch, created_by, approved_by | yes |
| `listing_status_history` | `id` | workspace, listing, changed_by user | yes |

---

## 5. Platform and kit tables (implemented, not in the business ER diagram)

| Table | Role |
|---|---|
| `roles`, `permissions`, `model_has_roles`, `model_has_permissions`, `role_has_permissions` | Spatie team-scoped RBAC |
| `workspace_invitations` | Email invitations to a workspace |
| `user_settings`, `app_settings` | User and application settings |
| `personal_access_tokens` | Sanctum API tokens |
| `notifications` | Database notifications |
| `email_templates`, `mail_layouts`, `mail_settings` | Email template and transport configuration |
| `modules`, `workspace_module_features` | Module registry and per-workspace feature flags |
| `activity_log` | Audit trail with `workspace_id` |
| `file_items`, `file_shares`, `company_file_links`, `storage_snapshots` | Files, sharing and storage accounting |
| `conversations`, `conversation_user`, `messages` | Generic chat |
| `equipment`, `equipment_categories` | Starter-kit reference module; not housing domain |
| Laravel infrastructure | `cache`, `jobs`, `job_batches`, `failed_jobs`, `sessions`, `pulse_*` |

---

## 6. Planned relational extensions (R4–R8) — **Planned, not in the database**

| Phase | Tables | Principal relationships (planned) |
|---|---|---|
| R4 | `client_inquiries`, `inquiry_status_history`, `match_runs`, `property_matches`, `rental_applications`, `application_status_history` | inquiry → listing/property/client/branch; match_run → property_matches → listing + client profile; application → listing + unit + branch + client profile + assigned staff + history |
| R5 | `viewings`, `viewing_status_history`, `viewing_feedback_categories`, `viewing_feedback`, `viewing_feedback_reasons` | viewing → listing, property, unit, client, staff escort, optional inquiry; feedback one per viewing; reasons pivot to categories |
| R6 | `leases`, `lease_status_history`, `lease_parties`, `lease_documents`, `lease_signatures` | lease → unit, property, owner, client, executing staff, optional application, renewal parent; parties one-of owner/client; document version → file item; signature → document + signer |
| R7 | `rent_schedules`, `payments`, `payment_allocations`, `security_deposits`, `deposit_transactions`, `management_fees`, `owner_payouts`, `owner_payout_items`, `owner_payout_status_history` | schedules → lease; payments → lease/branch/client; allocations → payment + schedule; deposit → lease; transactions → deposit + optional payment; fees → lease + schedule + agreement terms; payouts → lease + items → payment/fee; history → payout |
| R8 | `maintenance_requests`, `maintenance_status_history`, `maintenance_updates`, `maintenance_costs`, `notification_delivery_logs`; conversation extension columns | request → property/unit/lease/reporter/assignee; updates and costs → request; delivery log → notifiable user + context |

Approved design details, exact column names and constraints are in `docs/database_schema/FINAL-INTEGRATED-SCHEMA.md`. Any implementation must re-verify them against that document before migration.

---

## 7. Limitations

1. The ER diagram draws only business relationships. Platform tables and composite foreign keys are documented in tables instead of lines.
2. Mermaid cannot draw composite foreign keys separately from the listed simple relationships; the diagram line for a composite FK is the logical relationship, while §3.1 is the physical constraint.
3. `property_types` and geography tables are global (no `workspace_id`); they are shared reference data and are not owned by a workspace.
4. Planned tables are included only as a summary so the assignment scope is complete. They are not implemented and must not be presented as the current schema.
