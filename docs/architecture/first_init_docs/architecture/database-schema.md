# Database Schema

## Scope and status

This repository uses one shared database/schema; workspaces are application-level tenants with `workspace_id` row filtering, not separate schemas or databases.

Evidence:
- `config/workspaces.php` explicitly says there is no schema/database-per-workspace and one database is shared.
- `app/Domains/Workspaces/Models/Concerns/BelongsToWorkspace.php:29-43` adds a global `workspace_id` scope and stamps creates with the active context.
- `app/Domains/Workspaces/Support/WorkspaceContext.php` activates a workspace for a request.

## Mermaid ER diagram

```mermaid
erDiagram
    users ||--o{ user_settings : has
    users ||--o{ workspace_user : belongs
    workspaces ||--o{ workspace_user : has
    users ||--o{ file_items : creates
    workspaces ||--o{ file_items : scopes
    file_items ||--o{ file_items : parent
    workspaces ||--o{ company_file_links : has
    file_items ||--o{ company_file_links : personal_file
    file_items ||--o{ company_file_links : company_parent
    users o|--o{ company_file_links : shared_by

    users ||--o{ conversations : creates
    users ||--o{ conversation_user : participates
    conversations ||--o{ conversation_user : has
    conversations ||--o{ messages : contains
    users o|--o{ messages : sends

    workspaces ||--o{ equipment_categories : has
    workspaces ||--o{ equipment : has
    equipment_categories o|--o{ equipment : categorizes
    file_items o|--o{ equipment : cover

    workspaces ||--o{ workspace_module_features : has
    modules ||--o{ workspace_module_features : overrides

    workspaces ||--o{ branches : has
    branches ||--o{ branch_user : assigns
    users ||--o{ branch_user : assigned_to
    users ||--o| branches : manages

    workspaces ||--o{ branch_service_areas : scopes
    branches ||--o{ branch_service_areas : covers
    islands ||--o{ branch_service_areas : covered_by

    atolls ||--o{ islands : groups
    islands ||--o{ local_areas : subdivides

    users ||--o{ owner_profiles : has
    users ||--o{ client_profiles : has
    workspaces ||--o{ identity_registry : scopes
    workspaces ||--o{ owner_profiles : scopes
    workspaces ||--o{ client_profiles : scopes
    workspaces ||--o{ client_preferences : scopes
    identity_registry ||--o{ owner_profiles : identifies
    identity_registry ||--o{ client_profiles : identifies
    client_profiles ||--o{ client_preferences : prefers
    client_profiles ||--o{ client_preferred_islands : prefers
    islands ||--o{ client_preferred_islands : preferred_by
    client_profiles ||--o{ client_preferred_local_areas : prefers
    local_areas ||--o{ client_preferred_local_areas : preferred_by
    client_profiles ||--o{ client_preferred_property_types : prefers
    property_types ||--o{ client_preferred_property_types : preferred_by

    users {
        bigint id PK
        string first_name
        string last_name
        string email UK
        timestamp email_verified_at
        string password
        boolean is_super_admin
        timestamp banned_at
        uuid public_id UK
    }
    user_settings {
        bigint id PK
        bigint user_id FK
        json settings
    }
    workspaces {
        bigint id PK
        string slug UK
        string name
        string status
        json data
        boolean files_feature_enabled
        boolean company_files_enabled
        bigint storage_quota_bytes
    }
    workspace_user {
        bigint workspace_id PK_FK
        bigint user_id PK_FK
        timestamp created_at
        timestamp updated_at
    }
    equipment_categories {
        bigint id PK
        bigint workspace_id FK
        string name
        string color
        text description
        timestamp deleted_at
    }
    equipment {
        bigint id PK
        bigint workspace_id FK
        bigint equipment_category_id FK
        bigint cover_file_item_id FK
        string name
        string serial
        text notes
        timestamp deleted_at
    }
    file_items {
        bigint id PK
        uuid uuid UK
        bigint workspace_id FK
        bigint user_id FK
        bigint parent_id FK
        bigint owner_id
        string owner_type
        string type
        string scope
        string name
        bigint size
        timestamp deleted_at
    }
    company_file_links {
        bigint id PK
        bigint workspace_id FK
        bigint file_item_id FK
        bigint company_parent_id FK
        bigint shared_by_user_id FK
    }
    modules {
        bigint id PK
        string key UK
        string name
        boolean enabled
        string morph_alias
        json capabilities
        json features
    }
    workspace_module_features {
        bigint id PK
        bigint workspace_id FK
        bigint module_id FK
        json features
    }
    conversations {
        bigint id PK
        bigint created_by FK
        string title
        boolean is_group
        timestamp last_message_at
    }
    conversation_user {
        bigint id PK
        bigint conversation_id FK
        bigint user_id FK
        timestamp last_read_at
    }
    messages {
        bigint id PK
        bigint conversation_id FK
        bigint user_id FK
        text body
        boolean is_encrypted
        string type
    }
    permissions {
        bigint id PK
        string name
        string guard_name
    }
    roles {
        bigint id PK
        bigint team_id
        string name
        string guard_name
    }
    model_has_roles {
        bigint role_id FK
        bigint team_id
        bigint model_id
        string model_type
    }
    role_has_permissions {
        bigint permission_id FK
        bigint role_id FK
    }
    branches {
        bigint id PK
        bigint workspace_id FK
        string name
        string slug
        string address
        boolean is_active
        bigint manager_id FK
    }
    branch_user {
        bigint branch_id PK_FK
        bigint user_id PK_FK
    }
    branch_service_areas {
        bigint id PK
        bigint workspace_id FK
        bigint branch_id FK
        bigint island_id FK
    }
    countries {
        bigint id PK
        char iso_code UK
        char iso3_code
        string name
    }
    atolls {
        bigint id PK
        string name
        string name_dv
        string code
    }
    islands {
        bigint id PK
        bigint atoll_id FK
        string name
        boolean is_active
    }
    local_areas {
        bigint id PK
        bigint island_id FK
        string name
        boolean is_active
    }
    identity_registry {
        bigint id PK
        bigint workspace_id FK
        string document_type
        text id_number_encrypted
        char id_hash
    }
    owner_profiles {
        bigint id PK
        bigint workspace_id FK
        bigint user_id FK
        bigint identity_registry_id FK
        string status
        string phone
        string island
        text bank_account_number
    }
    client_profiles {
        bigint id PK
        bigint workspace_id FK
        bigint user_id FK
        bigint identity_registry_id FK
        string status
        string phone
        text preferred_islands
        decimal max_rent_budget
    }
```

## Table list

### Authentication and account tables
- `users`: names, unique email, password, email verification, ban fields, public UUID, super-admin flag, two-factor and profile columns. Eloquent: `app/Domains/Users/Models/User.php`.
- `password_reset_tokens`: email primary key and reset token.
- `sessions`: PHP session storage and optional user id.
- `personal_access_tokens`: Sanctum API tokens, polymorphic tokenable owner.
- `two_factor_*` columns: Fortify fields added to `users`.
- `user_settings`: JSON preferences, last-workspace state and dashboard settings.

Evidence: `database/migrations/0001_01_01_000000_create_users_table.php`, `2026_04_09_214216_add_two_factor_columns_to_users_table.php`, `2026_04_09_214216_create_personal_access_tokens_table.php`, `2026_04_18...` and `app/Domains/Users/Models/User.php`.

### Authorization and multi-tenant roles
- `roles`, `permissions`, `role_has_permissions`.
- `model_has_roles` and `model_has_permissions` support polymorphic assignments.
- Spatie teams are enabled; `roles.team_id` and assignment pivot `team_id` scope roles to a workspace. `team_id` is nullable on roles, allowing platform-level role design while the user is platform-super-admin via `users.is_super_admin`, not a team role.

Evidence: `config/permission.php:118-129`, `database/migrations/2026_04_07_173421_create_permission_tables.php`, `app/Domains/Users/Models/User.php:128-142`, `app/Domains/Access/Models/Role.php`.

### Workspace and membership tables
- `workspaces`: slug, name, status, JSON data, file flags and quotas.
- `workspace_user`: composite membership key between workspace and user.
- `workspace_invitations`: implemented invitation records; inspect/confirm exact columns before relying on it.

Evidence: `database/migrations/2019_09_15_000010_create_workspaces_table.php`, `2026_04_16_195151_create_workspace_user_table.php`, `app/Domains/Workspaces/Models/Workspace.php`, and `app/Domains/Workspaces/Models/WorkspaceInvitation.php`.

### Module tables
- `modules`: platform-global registry, enabled flag, morph alias and JSON features/capabilities.
- `workspace_module_features`: per-workspace feature overrides; unique `(workspace_id, module_id)`.

Evidence: migrations `2026_05_30_030000_create_modules_table.php` and `2026_05_30_050000_create_workspace_module_features_table.php`.

### Chat tables
- `conversations`: direct/group conversation metadata and last-message timestamp.
- `conversation_user`: participants plus `last_read_at`; unique per participant/conversation.
- `messages`: belongs to conversation and optional sender; encryption/type flags.

Evidence: migrations `2026_04_19_100000...` through `100002...` and `app/Domains/Chat/Models/Conversation.php`.

### File tables
- `file_items`: workspace, uploader, polymorphic owner, parent folder, scope, type, name, MIME and size. It has soft deletes and a UUID.
- `company_file_links`: workspace, personal file, target company folder and sharing user. Unique `(workspace_id, file_item_id)`.
- Spatie `media` table stores physical media metadata and conversions.

Evidence: `database/migrations/2026_04_20_160207_create_file_items_table.php`, `2026_04_24_100002_create_company_file_links_table.php`, `2026_04_15_171046_create_media_table.php`, `app/Domains/Files/Models/FileItem.php`.

### Implemented demo/business-domain tables
- `equipment_categories`: workspace-scoped lookup; name, colour, description and soft delete.
- `equipment`: workspace-scoped equipment record; category and cover-file foreign keys; name, serial and notes.
- These are clearly implemented as starter-kit demo modules, not property-management entities.

Evidence: `database/migrations/2026_05_27_115000_create_equipment_categories_table.php`, `2026_05_27_120000_create_equipment_table.php`, `app/Domains/Equipment/Models/Equipment.php`, `app/Domains/EquipmentCategory/Models/EquipmentCategory.php`.

### Branch module tables (Phase 1 + Phase 01 coverage)
- `branches`: the workspace's physical offices (Malé / Hulhumalé / Villingili); `name` and `slug` unique per workspace, archive via `is_active`, optional single `manager_id` FK (must be assigned staff — controller invariant). Blueprint deviation note: the master blueprint §2.1 also lists `code/phone/email`; the adopted lean schema omits them until a consumer exists (see `docs/phases/phase_01_geography/geography.md`).
- `branch_user`: staff assignments; composite PK `(branch_id, user_id)`, timestamps.
- `branch_service_areas`: branch location coverage (blueprint §2.5); `unique(workspace_id, branch_id, island_id)` plus the composite FK `(workspace_id, branch_id) → branches(workspace_id, id)` built on the `branches` workspace anchor `unique(workspace_id, id)` — workspace consistency is a database invariant.

Evidence: `database/migrations/2026_06_02_100000_create_branches_table.php`, `2026_06_02_100100_create_branch_user_table.php`, `2026_06_05_100000_add_workspace_id_id_anchor_to_branches_table.php`, `2026_06_05_100500_create_branch_service_areas_table.php`, `app/Domains/Branches/Models/Branch.php`, `app/Domains/Branches/Models/BranchServiceArea.php`, `docs/phases/phase_1/branches.md`.

### Profile tables (Phase R1 — hardened, workspace-scoped)
- `identity_registry`: the canonical identity-document row per workspace (AD-05). `id_number_encrypted` (dedicated `IDENTITY_ENCRYPTION_KEY`, AES-256-GCM `enc:v1:` payload), `id_hash` = HMAC-SHA256(document_type + normalised number, `IDENTITY_BLIND_INDEX_KEY`), `unique(workspace_id, document_type, id_hash)` (BR-16) + the workspace anchor `unique(workspace_id, id)`, optional `issuing_country_id` → countries. Hash/ciphertext are hidden from every serialization; rows are created only through `IdentityVault::findOrCreate`. No soft delete (erasure is the controlled AD-07 workflow).
- `owner_profiles` (rebuilt): workspace-scoped rows — `unique(workspace_id, user_id)` (a user may own property in several workspaces, AD-03), user FK RESTRICT, `branch_id`/`identity_registry_id` composite workspace-safe FKs (`unique(identity_registry_id)` = max one owner profile per identity), `status` (`pending|active|suspended`), `phone_verified_at` (BR-14 gate), verification columns, encrypted-cast `bank_account_number`/`payout_notes` (never logged), `deleted_at` soft delete (AD-07). Legacy `id_type`/`id_number`/`id_expiry_date` columns dropped after the verified backfill moved them into the registry.
- `client_profiles` (rebuilt): the same hardening + `managed_by_user_id` (AR-33 staff relationship, SET NULL), `nationality_country_id` → countries, `status` (`pending|active|inactive|blocked`), `date_of_birth` deliberately non-indexed/non-searchable (BR-15). Transitional `preferred_islands` free text retained (parsed into the pivots; drop deferred to R4 — deviation D2 of the phase log).
- `client_preferences`: structured matching criteria — the ONLY R4 matching input. Partial unique index `client_preferences_one_default_per_client` (`client_profile_id WHERE is_default = 1`) + workspace anchor + composite FK `(workspace_id, client_profile_id)`. BR-15: no sex/date-of-birth anywhere (static test).
- `client_preferred_islands` / `client_preferred_local_areas` / `client_preferred_property_types`: pure pivots on the profile (composite PK, CASCADE both sides, reverse-lookup indexes).
- Authorization: unchanged permissions (`view/manage owner profiles`, `view/manage client profiles`, `view owner sensitive data`); every reveal of the identity/payout payload writes a `sensitive_access` activity entry; lifecycle transitions (verify/suspend/block) go through `ProfileLifecycle`; user deletion with profiles is blocked (RESTRICT) with a friendly admin error.

Evidence: `database/migrations/2026_06_08_*` (12 R1 migrations), `app/Domains/Profiles/` (models, services incl. `IdentityVault`, controllers), `database/seeders/{PropertyTypeSeeder,ProfileDemoSeeder}.php`, `docs/phases/phase_02_profiles/{PHASE-LOG.md,profiles.md}`.

### Property-type reference table (Phase R1)
- `property_types`: global vocabulary (`apartment`, `flat`, `house`, `commercial_unit` — `code` unique); registrations (R2) and client preferences classify against it. Managed by `PropertyTypeSeeder`, not CRUD.

### Geography reference tables (Phase 01)
- `countries`: ISO 3166-1 rows; `iso_code` char(2) unique, optional `iso3_code`. Global — no workspace column.
- `atolls`: the 19 administrative atolls; optional canonical `code` (`HA`, `HD`, `K`, …). Global.
- `islands`: belong to an atoll (NOT NULL FK); `unique(atoll_id, name)`, `index(atoll_id, is_active)`; `is_active` retirement flag. Global.
- `local_areas`: wards/neighbourhoods inside an island; `unique(island_id, name)`. Global.
- `name_dv`/`island_code` are seeded NULL until an authoritative Dhivehi source exists — never invented.

Evidence: `database/migrations/2026_06_05_100100_create_countries_table.php` … `2026_06_05_100400_create_local_areas_table.php`, `app/Domains/Geography/Models/Island.php`, `database/seeders/GeographySeeder.php`, `docs/phases/phase_01_geography/geography.md`.

### Other implemented tables
The migration set also includes app settings, notifications, mail settings/templates/layouts, activity log, pulse, cache/jobs, backups and file-share tables. These are infrastructure or starter domains rather than property-domain entities.

## Important indexes
- Unique `workspaces.slug`, `users.email`, `equipment_categories`/`equipment` and chat uniqueness.
- Composite workspace indexes on `file_items`, equipment and categories.
- Permission team and morph indexes/pivot primary keys.
- `conversation_user` unique `(conversation_id,user_id)` and lookup `(user_id,conversation_id)`.
- Branches: `unique(workspace_id, slug)`, `unique(workspace_id, name)`, `index(workspace_id, is_active)`, `index(manager_id)`, and the workspace anchor `unique(workspace_id, id)` used by composite foreign keys.
- `branch_service_areas`: `unique(workspace_id, branch_id, island_id)` and `index(island_id)`; islands/atolls/local areas per their blueprint uniqueness rules.
- Identity/profiles (Phase R1): `identity_registry` `unique(workspace_id, document_type, id_hash)` + anchor; profiles `unique(workspace_id, user_id)` + anchors + `unique(identity_registry_id)` + `(workspace_id, status)` / `(workspace_id, branch_id)` indexes; `client_preferences` partial unique (`client_profile_id WHERE is_default = 1`) + `(workspace_id, client_profile_id)`; preference pivots composite PKs + reverse indexes.
- PostgreSQL trigram/performance migrations add search indexes for the starter-kit domains.

## Property-management relevance
- **Implemented:** users, workspaces/memberships, workspace roles (Spatie teams), files, activity log, chat, the Branch module (branches, staff assignments, managers), the normalized geography layer (countries, atolls, islands, local_areas) with branch location coverage (`branch_service_areas`), the global `property_types` vocabulary, and the Phase R1 identity layer: `identity_registry` (encrypted + blind-indexed), workspace-scoped hardened `owner_profiles` / `client_profiles` (soft delete, RESTRICT user FK, lifecycle), `client_preferences` + preferred-location pivots.
- **Not yet implemented:** property registrations/properties/units, listings, viewings, applications/leases, payments/deposits/payouts, maintenance — phases R2–R8 of the implementation roadmap. Branch-level visibility (`BranchAccess`) is deferred to R2 (UD-01).
- **Design deviations tracked in** `docs/phases/phase_01_geography/geography.md` (branch code/phone/email, pivot history columns, Dhivehi names) and `docs/phases/phase_2/roles-and-profiles.md` (user-level profiles vs blueprint workspace profiles).

## Source references
- `database/migrations/`
- `config/workspaces.php`
- `config/permission.php`
- `app/Domains/Workspaces/Models/Concerns/BelongsToWorkspace.php`
- `app/Domains/Workspaces/Models/Workspace.php`
- `app/Domains/Users/Models/User.php`
- `app/Domains/Files/Models/FileItem.php`
- `app/Domains/Equipment/Models/Equipment.php`
- `app/Domains/EquipmentCategory/Models/EquipmentCategory.php`
