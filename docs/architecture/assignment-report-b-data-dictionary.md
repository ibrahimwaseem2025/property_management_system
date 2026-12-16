# Assignment Report B — Data Dictionary

**Deliverable:** B. Data Dictionary
**System:** HOUSING_4_RAAJJE
**Date:** 2026-12-16
**Scope:** all implemented business tables in the audited migrations, plus the platform tables the assignment depends on; planned R4–R8 tables are catalogued separately and labelled Planned.

**Conventions**
- Types are the migration types; `string(n)` = varchar(n), `decimal(p,s)` fixed-point.
- `workspace_id` on business tables is the row-level tenant key. `BelongsToWorkspace` filters queries to the active workspace and stamps the value on create. On central/admin routes the scope is inert.
- Composite workspace-safe foreign keys have the form `(workspace_id, child_id) → parent(workspace_id, id)`. They make cross-workspace references impossible at database level.
- Enumerations are stored as strings and cast to PHP backed enums in the domain layer. Database CHECK constraints are used only where a migration states it (for example ownership percentage on PostgreSQL with SQLite triggers).
- Status labels: **Implemented**, **Partially implemented**, **Planned**.

---

## 1. Domain glossary

| Term | Definition |
|---|---|
| Workspace | Tenant boundary. In multi-tenant mode reached under `/w/{workspace}`; in single-tenant mode routes mount at the root. |
| Branch | Physical office of the housing company inside a workspace. |
| Service area | Mapping of an island to the branch that covers it; used to derive the responsible branch. |
| Owner profile | Workspace-scoped record for a Property Owner user. |
| Client profile | Workspace-scoped record for a Client/Tenant user. |
| Identity registry | Encrypted store of an identity document number with an HMAC blind index for duplicate detection. |
| Property registration | Owner's submission of a property for management review. |
| Property | Approved physical asset record. It has no owner column; ownership is held in `property_ownerships`. |
| Property unit | Rentable unit of a property. Its `operational_status` is physical condition only. |
| Ownership history | Dated rows linking a property and an owner profile with optional share percentage. |
| Management agreement | Mandate between property and owner profile; source of management fee terms. |
| Listing | Offer of one unit with publication and availability statuses and rent/lease bounds. |
| Availability vs occupancy | Listing `availability_status` is offer state; occupancy is not stored and is derived from an active lease in planned R6. |
| Identity vault | Service that normalises, encrypts and hashes identity numbers (`IdentityVault`). |
| Reference allocator | Service that issues race-free references per workspace and sequence type (`ReferenceAllocator`). |

---

## 2. Enumerations and controlled values (implemented)

| Field | Values | Where enforced |
|---|---|---|
| `owner_profiles.status` | `pending`, `active`, `suspended` | `OwnerProfileStatus` enum, `ProfileLifecycle` |
| `client_profiles.status` | `pending`, `active`, `inactive`, `blocked` | `ClientProfileStatus` enum, `ProfileLifecycle` |
| `property_registrations.status` | `draft`, `submitted`, `under_review`, `changes_requested`, `approved`, `rejected`, `withdrawn` | `RegistrationStatus` enum, `PropertyLifecycle` |
| `properties.operational_status` | `active`, `inactive`, `under_maintenance`, `retired` | `PropertyOperationalStatus` enum |
| `property_units.operational_status` | `active`, `under_maintenance`, `unavailable`, `retired` | `UnitOperationalStatus` enum |
| `property_units.furnished_status` | `unfurnished`, `semi_furnished`, `furnished` | `UnitFurnishedStatus` enum |
| `property_ownerships.verification_status` | `unverified`, `verified`, `rejected` | `OwnershipVerificationStatus` enum |
| `property_management_agreements.status` | `draft`, `active`, `terminated`, `expired` | `AgreementStatus` enum |
| `property_management_agreements.fee_type` | `percentage`, `fixed_amount` | `AgreementFeeType` enum |
| `property_listings.publication_status` | `draft`, `pending_approval`, `published`, `suspended`, `withdrawn`, `expired` | `ListingPublicationStatus` enum + transition map |
| `property_listings.availability_status` | `available`, `reserved`, `rented`, `under_maintenance`, `unavailable` | `ListingAvailabilityStatus` enum; not mass-assignable |
| `workspace_sequences.sequence_type` | `property`, `listing`, `inquiry`, `application`, `viewing`, `lease`, `payment`, `deposit`, `payout` | `SequenceType` enum |
| `client_preferences.furnished_preference` | `any`, `furnished`, `unfurnished` (nullable) | application/controller validation |
| `branches.is_active` | boolean; archive = false | branch controller |
| `property_ownerships.ownership_percentage` | nullable; when present > 0 and ≤ 100 | database CHECK on PostgreSQL / triggers on SQLite |

---

## 3. Implemented tables

### 3.1 Identity, access and platform

#### `users` — **Implemented**
| Column | Type | Key / note |
|---|---|---|
| id | bigint | PK |
| public_id | uuid | unique; non-enumerable profile URL key |
| first_name, last_name | string | required, set at registration |
| email | string | unique |
| email_verified_at | timestamp | nullable |
| password | string | hashed |
| two_factor_secret, two_factor_recovery_codes, two_factor_confirmed_at | text/timestamp | nullable; Fortify TOTP 2FA |
| banned_at | timestamp | nullable; `EnsureUserIsNotBanned` |
| is_super_admin | boolean | platform super-user; bypasses gates via `Gate::before` |
| platform_permissions | json | delegated platform capabilities (for example manage email templates) |
| headline, bio, location, website | string/text | nullable profile fields |
| remember_token, timestamps | | Laravel standard |
No soft deletes. Deletion is blocked by RESTRICT foreign keys from profiles or handled by admin anonymisation/ban flows.

#### `workspaces` — **Implemented**
`id` PK · `slug` unique · `name` · `status` default `active` · `data` json nullable · feature columns including `files_feature_enabled`, `company_files_enabled`, plus company-file and chat/storage settings added by later migrations · `timestamps`.

#### `workspace_user` — **Implemented**
Membership pivot: `workspace_id` FK CASCADE, `user_id` FK CASCADE, timestamps. Team role assignments live in `model_has_roles` with `team_id = workspace_id`.

#### `workspace_invitations` — **Implemented**
`id` · `workspace_id` FK CASCADE · `email` · `role` default `User` · `token(64)` unique · `invited_by_user_id` FK SET NULL · `expires_at` nullable · `accepted_at` nullable · timestamps.

#### Spatie permission tables — **Implemented**
`permissions` (`id`, `name`, `guard_name`, unique pair), `roles` (`id`, `team_id` nullable, `name`, `guard_name`, unique), `model_has_permissions`, `model_has_roles` (includes `team_id` for teams mode), `role_has_permissions`. Role templates have `team_id = null`; assignments carry the workspace id as `team_id`.

#### `user_settings` — **Implemented**
`id` · `user_id` FK CASCADE · `settings` jsonb default `{}` · timestamps.

#### `personal_access_tokens` — **Implemented**
Sanctum API tokens (standard columns: tokenable morph, name, token hash, abilities, expiry, last used).

#### `notifications` — **Implemented**
Laravel database notifications: uuid PK, `type`, `notifiable` morph, `data` text, `read_at` nullable, timestamps.

#### `app_settings` — **Implemented**
Single settings row: `site_up`, `registration_open`, `login_enabled`, `require_email_verification`, `default_role`, `require_2fa_for_admins`, `send_welcome_notification`, `maintenance_message`, `announcement_banner`, `announcement_severity`, plus feature flags and limits added by later migrations (files, company files, upload and chat size limits, storage defaults). Cached in Redis and busted on save.

#### `modules` and `workspace_module_features` — **Implemented**
`modules`: `key` unique, `name`, `morph_alias`, `enabled`, `capabilities` json, `parent_key` nullable, timestamps. Seeded keys: `equipment`, `equipment_category`, `branch`, `owner_profile`, `client_profile`, `properties`, `listings`.
`workspace_module_features`: per-workspace overrides and per-capability flags.

#### `activity_log` — **Implemented**
Spatie activity log with a `workspace_id` column: log name, description, causer, subject morph, properties json, batch uuid, timestamps. Written by `LogsActivity` on models and by explicit sensitive-access entries.

#### `file_items`, `file_shares`, `company_file_links` — **Implemented**
`file_items`: id, uuid unique, workspace_id, user_id, parent_id, type (`folder|file`), name, mime_type, size, metadata json, scope/polymorphic owner columns (`owner_type`, `owner_id`), soft deletes, timestamps. Owners include users, workspaces and entities via the `FileOwner` contract.
`file_shares`: token unique, file_item_id FK CASCADE, created_by, expires_at, password_hash nullable, view_count, last_viewed_at.
`company_file_links`: workspace_id, file_item_id unique per workspace, company_parent_id, shared_by_user_id.

#### `conversations`, `conversation_user`, `messages` — **Implemented (generic)**
`conversations`: id, title nullable, is_group, created_by, last_message_at, timestamps.
`conversation_user`: id, conversation_id, user_id, last_read_at, timestamps, unique pair.
`messages`: id, conversation_id, user_id nullable, body text, is_encrypted, type default `text`, timestamps.
No workspace or business-context columns yet; planned R8 adds them additively.

#### Email template tables — **Implemented**
`email_templates`, `mail_layouts`, `mail_settings` store editable MJML/HTML templates, shared layout branding and SMTP transport settings. Registry copy lives in `config/mail-templates.php`.

### 3.2 Organisation and geography

#### `countries` — **Implemented (global, no workspace)**
`id` PK · `iso_code(2)` unique · `iso3_code(3)` nullable · `name(100)` · timestamps. Seeded with 60 countries.

#### `atolls` — **Implemented (global)**
`id` PK · `name(100)` · `name_dv` nullable · `code` nullable · timestamps. 19 seeded atolls.

#### `islands` — **Implemented (global)**
`id` PK · `atoll_id` FK CASCADE · `name(120)` · `name_dv` nullable · `island_code` nullable · `is_active` default true · timestamps. Unique `(atoll_id, name)`. Seeded islands include Malé, Hulhumalé, Villingili.

#### `local_areas` — **Implemented (global)**
`id` PK · `island_id` FK CASCADE · `name(120)` · `name_dv` nullable · `is_active` default true · timestamps. Unique `(island_id, name)`.

#### `branches` — **Implemented**
| Column | Type | Key / note |
|---|---|---|
| id | bigint | PK; anchor unique `(workspace_id, id)` |
| workspace_id | FK workspaces | CASCADE |
| name | string(120) | unique per workspace |
| slug | string(120) | unique per workspace; immutable after create |
| address | string | nullable |
| is_active | boolean | default true; archive sets false |
| manager_id | FK users | nullable SET NULL; manager must be assigned staff |
| timestamps | | no soft deletes |
Indexes: `(workspace_id, is_active)`, `manager_id`.

#### `branch_user` — **Implemented**
Composite PK `(branch_id, user_id)`; both FKs CASCADE; timestamps; index on `user_id`. Assigns staff to a branch.

#### `branch_service_areas` — **Implemented**
`id` PK · `workspace_id` FK CASCADE · `branch_id` unsigned bigint, composite FK `(workspace_id, branch_id) → branches(workspace_id, id)` CASCADE · `island_id` FK CASCADE · timestamps. Unique `(workspace_id, branch_id, island_id)`; index on `island_id`.

### 3.3 Identity and portal profiles (Phase R1)

#### `property_types` — **Implemented (global)**
`id` · `code(40)` unique · `name(100)` · `description` nullable · `is_active` default true · timestamps.

#### `identity_registry` — **Implemented**
| Column | Type | Key / note |
|---|---|---|
| id | bigint | PK; anchor unique `(workspace_id, id)` |
| workspace_id | FK workspaces | CASCADE |
| document_type | string(20) | `national_id` or `passport` |
| id_number_encrypted | text | AES-256-GCM ciphertext `enc:v1:...`; hidden from serialization |
| id_hash | char(64) | HMAC-SHA256 blind index; hidden from serialization |
| issuing_country_id | FK countries | nullable RESTRICT |
| issued_at, expires_at | date | nullable |
| created_by_user_id | FK users | nullable SET NULL |
| timestamps | | |
Unique `(workspace_id, document_type, id_hash)`. Rows are created only through `IdentityVault::findOrCreate()`.

#### `owner_profiles` — **Implemented**
| Column | Type | Key / note |
|---|---|---|
| id | bigint | PK; anchor unique `(workspace_id, id)` |
| workspace_id | FK workspaces | CASCADE |
| user_id | FK users | RESTRICT; unique `(workspace_id, user_id)` |
| branch_id | unsigned bigint | nullable; composite FK `(workspace_id, branch_id) → branches` |
| identity_registry_id | unsigned bigint | nullable; composite FK `(workspace_id, identity_registry_id) → identity_registry(workspace_id, id)`; unique |
| status | string(15) | default `pending`; enum above |
| phone, alt_phone | string(30) | nullable |
| address | string | nullable |
| island | string(120) | nullable, indexed |
| phone_verified_at | timestamp | nullable; BR-14 gate source |
| verified_by_user_id | FK users | nullable SET NULL |
| verified_at | timestamp | nullable |
| payout_method | string(20) | default `bank_transfer`; `bank_transfer` or `cash` |
| bank_name, bank_account_holder | string(120) | nullable |
| bank_account_number | text | encrypted cast; nullable |
| payout_notes | text | encrypted cast; nullable |
| timestamps, deleted_at | | soft deletes (AD-07) |
Indexes: `(workspace_id, status)`, `(workspace_id, branch_id)`, `island`.

#### `client_profiles` — **Implemented**
Same identity keys as owner profile: `id`, `workspace_id` FK CASCADE, `user_id` FK RESTRICT with unique `(workspace_id, user_id)`, `branch_id` composite FK, `identity_registry_id` composite FK with unique, `status` default `pending`, `phone`, `alt_phone`, `phone_verified_at`, `verified_by_user_id`, `verified_at`, timestamps, `deleted_at`.
Additional columns: `managed_by_user_id` FK users nullable, `date_of_birth` date nullable, `nationality` string nullable, `nationality_country_id` FK countries nullable RESTRICT, `household_size` unsigned int nullable, `preferred_islands` text nullable (legacy snapshot retained per R1-D2), `min_bedrooms`, `max_bedrooms` smallint nullable, `furnished` string(20) default `any`, `max_rent_budget` decimal(12,2) nullable, `currency` char(3) default `MVR`, `notes` text nullable.

#### `client_preferences` — **Implemented**
`id` PK · `workspace_id` FK CASCADE · `client_profile_id` unsigned bigint, composite FK `(workspace_id, client_profile_id) → client_profiles(workspace_id, id)` CASCADE · `preference_name(120)` nullable (NULL for default row) · `min_bedrooms`, `max_bedrooms` smallint nullable · `min_budget`, `max_budget` decimal(12,2) nullable · `currency` char(3) default `MVR` · `furnished_preference(20)` nullable · `preferred_lease_months` smallint nullable · `is_default` boolean default false · timestamps.
Partial unique index `client_preferences_one_default_per_client` on `client_profile_id WHERE is_default = 1`. Index `(workspace_id, client_profile_id)`.

#### `client_preferred_islands`, `client_preferred_local_areas`, `client_preferred_property_types` — **Implemented**
Pivot tables hanging off the client profile:
- `client_preferred_islands`: PK `(client_profile_id, island_id)`; both FKs CASCADE; `created_at`.
- `client_preferred_local_areas`: PK `(client_profile_id, local_area_id)`; both FKs CASCADE; `created_at`.
- `client_preferred_property_types`: PK `(client_profile_id, property_type_id)`; both FKs CASCADE; `created_at`.

### 3.4 Property foundation (Phase R2)

#### `workspace_sequences` — **Implemented**
`id` PK · `workspace_id` FK CASCADE · `sequence_type(40)` · `prefix(20)` nullable · `current_value` unsigned bigint default 0, monotonic · `reset_period(20)` nullable (reserved) · timestamps. Unique `(workspace_id, sequence_type)`.

#### `properties` — **Implemented**
| Column | Type | Key / note |
|---|---|---|
| id | bigint | PK; anchor unique `(workspace_id, id)` |
| workspace_id | FK workspaces | CASCADE |
| property_code | string(40) | unique `(workspace_id, property_code)`; allocated from `property` sequence |
| property_type_id | FK property_types | RESTRICT |
| name | string(180) | |
| description | text | nullable |
| island_id | FK islands | RESTRICT |
| local_area_id | FK local_areas | nullable RESTRICT |
| house_name, plot_name, goalhi | string(150) | nullable |
| address_line | text | nullable |
| latitude, longitude | decimal(10,7) | nullable |
| year_built, total_floors | smallint | nullable |
| operational_status | string(30) | default `active`; condition of asset |
| branch_id | unsigned bigint | composite FK `(workspace_id, branch_id) → branches` RESTRICT; derived at approval |
| created_by_user_id | FK users | RESTRICT |
| updated_by_user_id | FK users | nullable SET NULL |
| timestamps, deleted_at | | soft deletes |
Indexes: `(workspace_id, island_id)`, `(workspace_id, operational_status)`, `(workspace_id, branch_id)`.

#### `property_units` — **Implemented**
`id` PK; anchor `(workspace_id, id)` unique · `workspace_id` FK CASCADE · `property_id` composite FK `(workspace_id, property_id) → properties` RESTRICT · `unit_code(50)` unique `(workspace_id, property_id, unit_code)` · `floor_number` smallint nullable · `bedrooms` smallint not null · `bathrooms` decimal(3,1) nullable · `area_sqm` decimal(10,2) nullable · `furnished_status(20)` · `operational_status(30)` default `active` (condition only) · timestamps, `deleted_at`.
Indexes: `(workspace_id, operational_status)`, `(workspace_id, bedrooms)`.

#### `property_registrations` — **Implemented**
Columns: `id`; anchor `(workspace_id, id)` unique; `workspace_id` FK CASCADE; `owner_profile_id` composite FK → `owner_profiles` RESTRICT; `branch_id` nullable composite FK → `branches` RESTRICT; `assigned_to_user_id` FK users nullable SET NULL; `property_type_id` FK RESTRICT; `proposed_name(180)` nullable; `house_name`, `plot_name`, `goalhi` nullable; `island_id` FK RESTRICT; `local_area_id` nullable FK RESTRICT; `address_details` text nullable; `room_count` smallint not null; `bathroom_count` decimal(3,1) nullable; `furnished_status(20)`; `target_monthly_rent` decimal(12,2); `currency_code` char(3) default `MVR`; `owner_verified_phone(30)` nullable; `status(30)` default `draft`; `submitted_at` nullable; `reviewed_by_user_id` nullable FK SET NULL; `reviewed_at` nullable; `rejection_reason` text nullable; `approved_property_id` nullable composite FK → `properties` RESTRICT with UNIQUE (one conversion per registration and one registration per property); timestamps.
Indexes: `(workspace_id, status, submitted_at)`, `(workspace_id, assigned_to_user_id)`.

#### `property_registration_history` — **Implemented**
`id` PK · `workspace_id` FK CASCADE · `registration_id` FK `property_registrations` CASCADE · `old_status(30)` nullable · `new_status(30)` not null · `changed_by_user_id` nullable FK SET NULL · `remarks` text nullable · `created_at` nullable (append-only, no updated_at). Index `(workspace_id, registration_id, created_at)`.

#### `property_ownerships` — **Implemented**
`id` PK; anchor `(workspace_id, id)` unique · `workspace_id` FK CASCADE · `property_id` composite FK → `properties` RESTRICT · `owner_profile_id` composite FK → `owner_profiles` RESTRICT · `ownership_percentage` decimal(5,2) nullable (NULL = undivided; bounds enforced) · `valid_from` date not null · `valid_until` date nullable (NULL = current; must be after `valid_from`) · `ownership_reference(100)` nullable · `verification_status(30)` default `unverified` · `recorded_by_user_id` FK users RESTRICT · timestamps.
Indexes: `(workspace_id, property_id, valid_from)`, `(workspace_id, owner_profile_id)`.

#### `property_management_agreements` — **Implemented**
`id` PK; anchor `(workspace_id, id)` unique · `workspace_id` FK CASCADE · `property_id` composite FK → `properties` RESTRICT · `owner_profile_id` composite FK → `owner_profiles` RESTRICT · `agreement_reference(60)` unique `(workspace_id, agreement_reference)` · `status(30)` default `draft` · `effective_from` date · `effective_until` date nullable · `management_scope` text nullable · `fee_type(30)` nullable · `fee_value` decimal(12,2) nullable · `signed_at` timestamp nullable · `created_by_user_id` FK users RESTRICT · timestamps. Index `(workspace_id, property_id, status)`.

#### `property_media` — **Implemented**
`id` PK; anchor `(workspace_id, id)` unique · `workspace_id` FK CASCADE · `property_id` composite FK → `properties` CASCADE · `file_item_id` FK `file_items` nullable SET NULL · `caption(255)` nullable · `display_order` smallint default 0 · `is_primary` boolean default false (partial unique one primary per property) · timestamps. Index `(workspace_id, property_id, display_order)`.

### 3.5 Listings (Phase R3) — **Partially implemented**

#### `property_listings` — **Implemented schema and service; no HTTP/UI**
| Column | Type | Key / note |
|---|---|---|
| id | bigint | PK; anchor unique `(workspace_id, id)` |
| workspace_id | FK workspaces | CASCADE |
| property_id | unsigned bigint | composite FK → `properties` RESTRICT |
| property_unit_id | unsigned bigint | composite FK → `property_units` RESTRICT; one listing per unit by application rule |
| owner_profile_id | unsigned bigint | composite FK → `owner_profiles` RESTRICT |
| branch_id | unsigned bigint | composite FK → `branches` RESTRICT |
| listing_reference | string(50) | unique `(workspace_id, listing_reference)`; `LST-` + branch segment + counter |
| title | string(180) | |
| description | text | nullable |
| monthly_rent | decimal(12,2) | not null; `> 0` rule for future endpoints |
| currency_code | char(3) | default `MVR` |
| minimum_lease_months, maximum_lease_months | smallint | nullable |
| availability_status | string(30) | default `available`; not mass-assignable |
| publication_status | string(30) | default `draft`; not mass-assignable |
| available_from | date | nullable |
| published_at, expires_at | timestamp | nullable |
| created_by_user_id | FK users | RESTRICT |
| approved_by_user_id | FK users | nullable SET NULL |
| timestamps | | no soft delete |
Indexes: `(workspace_id, publication_status, availability_status)`, `(workspace_id, monthly_rent)`, `(workspace_id, branch_id)`, `(workspace_id, property_unit_id)`.

#### `listing_status_history` — **Implemented schema and service**
`id` PK; anchor `(workspace_id, id)` unique · `workspace_id` FK CASCADE · `listing_id` composite FK `(workspace_id, listing_id) → property_listings(workspace_id, id)` CASCADE · `old_status(30)` nullable · `new_status(30)` not null · `changed_by_user_id` nullable FK SET NULL (NULL = system/scheduled) · `reason` text nullable · `created_at` nullable (append-only). Index `(workspace_id, listing_id, created_at)`.

---

## 4. Planned tables (R4–R8) — **Planned, no code**

The full approved specification is in `docs/database_schema/FINAL-INTEGRATED-SCHEMA.md` and the reconciliation decisions in `SCHEMA-RECONCILIATION.md`. This dictionary lists the planned tables and their purpose so the assignment scope is visible. None of these tables exists in the audited migrations.

### 4.1 Acquisition and matching (R4)
| Table | Purpose | Key rules from the approved design |
|---|---|---|
| `client_inquiries` | Portal and walk-in inquiries | Client profile nullable for walk-ins; contact fields; branch; assignee; source `phone|walk_in|web|other`; status lifecycle |
| `inquiry_status_history` | Append-only inquiry status walk | workspace-safe history |
| `match_runs` | Header of each matching execution | Trigger, source, preference snapshot reference, counts, status |
| `property_matches` | Match result per listing and client | `match_score`, `match_reason` JSON, status `suggested|contacted|dismissed|converted`, unique `(listing_id, client_profile_id)`; matching reads preferences only |
| `rental_applications` | Client application for a listing/unit | Offered rent; one open application per client per unit (partial unique); `converted_to_lease` written only by R6 |
| `application_status_history` | Append-only application status walk | workspace-safe history |

### 4.2 Viewings and feedback (R5)
| Table | Purpose | Key rules |
|---|---|---|
| `viewings` | Scheduled viewing for a unit with staff escort | Future scheduling; staff escort; snapshot property/unit; status history |
| `viewing_status_history` | Append-only viewing status walk | |
| `viewing_feedback_categories` | Global reference of standardised reasons | Seeded codes such as PRICE_HIGH, LOCATION_FAR, ROOM_SIZE, CONDITION, FURNISHING, OTHER |
| `viewing_feedback` | One record per viewing | `interested`, `sentiment`, staff-only `comments`, owner-visible `owner_summary` |
| `viewing_feedback_reasons` | Feedback ↔ category pivot | Powers owner rejection-reason percentages |

### 4.3 Leases and contracts (R6)
| Table | Purpose | Key rules |
|---|---|---|
| `leases` | Contract header | `lease_reference` unique per workspace; executing staff id (FR-1); start/end/duration; rent; advance; deposit; currency; payment frequency; `approved_by_user_id/at`; `renewed_from_lease_id`; `renewal_reminder_sent_at`; partial unique one live lease per unit |
| `lease_status_history` | Append-only lease status walk | |
| `lease_parties` | Co-tenants and guarantors | Exactly one of owner profile or client profile |
| `lease_documents` | Versioned contract records | `document_version`, terms snapshot JSON, `file_item_id`, SHA-256 `document_hash`, `is_final`; signed version immutable |
| `lease_signatures` | Signature evidence | One per document and signer role (`owner`, `client`); typed name or signature file; hash at signing; IP and user agent |

### 4.4 Financial management (R7)
| Table | Purpose | Key rules |
|---|---|---|
| `rent_schedules` | Expected rent receivables | Types `monthly_rent|advance_rent|other`; voided fields; paid/overdue derived |
| `payments` | Append-only money-in ledger | Kinds `receipt|refund|reversal`; positive amount; receipt number unique per workspace; external reference; no update or delete paths |
| `payment_allocations` | Payment ↔ rent schedule allocation | Active sum ≤ payment amount and ≤ schedule amount; soft reversal fields |
| `security_deposits` | Deposit account per lease | Unique per lease; totals maintained by service |
| `deposit_transactions` | Deposit movements | `received|deduction|refund|adjustment`; deductions carry reason and actor |
| `management_fees` | Fee rows per lease/period | Rate snapshot; rule from active management agreement |
| `owner_payouts` | Payout header per lease per period month | Gross, fee, deductions, net; status `calculated|approved|paid|void`; unique `(lease_id, period_month)` |
| `owner_payout_items` | Payout line items | Exactly one of payment or management fee reference |
| `owner_payout_status_history` | Append-only payout status walk | |

### 4.5 Maintenance and communication (R8)
| Table | Purpose | Key rules |
|---|---|---|
| `maintenance_requests` | Reported maintenance issue | Property, unit, optional lease context; reporter user and optional profile; category string; priority; status lifecycle |
| `maintenance_status_history` | Append-only maintenance status walk | |
| `maintenance_updates` | Timeline entries | Separate `is_owner_visible` and `is_client_visible` flags; internal updates never sent to external users |
| `maintenance_costs` | Cost rows | Description, amount, currency, recorder, optional approver |
| `notification_delivery_logs` | Delivery attempts for alerts | Channel, recipient, outcome, failure reason; no message bodies |

### 4.6 Conversation extension (R8) — **Planned**
Additive columns on `conversations`: `kind` (`internal|mediated`, default `internal`), `context_type`, `context_id`, `workspace_id`, `branch_id`. No new table. Owner–client mediated threads only; no direct owner–client channel.

---

## 5. Data classification and protection (implemented)

| Data | Storage | Protection | Who can see |
|---|---|---|---|
| Identity document number | `identity_registry.id_number_encrypted` | AES-256-GCM with dedicated `IDENTITY_ENCRYPTION_KEY`; masked in normal payloads | Owner of profile, Admin, Branch Manager with `view owner sensitive data`; every reveal logged as `sensitive_access` |
| Identity blind index | `identity_registry.id_hash` | HMAC-SHA256 with separate key; hidden from serialization | internal only |
| Bank account number, payout notes | `owner_profiles.bank_account_number`, `payout_notes` | Laravel encrypted cast (`APP_KEY`); excluded from activity log | Owner self, Admin, Branch Manager with sensitive permission |
| Password and 2FA secrets | `users` | hashed / encrypted by Laravel | system only |
| Invitation and share tokens | `workspace_invitations.token`, `file_shares.token` | random token; share may have password hash | held by recipient |
| Activity log properties | `activity_log.properties` | sensitive profile columns excluded by model log options | Admin/monitoring |
| Personal data in general | profile, client demographic fields | workspace scoping, policies, soft delete | role-dependent |

---

## 6. Derived and not-stored data

| Value | Rule | Status |
|---|---|---|
| Property current owner | Current rows in `property_ownerships` where `valid_from ≤ today` and (`valid_until` null or `≥ today`) | Implemented |
| Unit occupancy | Not stored; will be derived from active lease | Planned (R6) |
| Searchable listing | `publication_status = published` AND `availability_status = available` AND (`expires_at` null or future) | Implemented as `scopeSearchable` |
| Rent paid / overdue | Not stored; will be derived from active allocation totals and due dates | Planned (R7) |
| Deposit balance | Not stored as truth; will be derived from deposit transaction sum | Planned (R7) |

---

## 7. Migration inventory (implemented domain tables)

| Area | Migrations |
|---|---|
| Geography | `2026_06_05_100100` to `2026_06_05_100500` |
| Branches | `2026_06_02_100000`, `2026_06_02_100100`, `2026_06_05_100000` |
| Profiles | `2026_06_03_100000`, `2026_06_03_100100`, `2026_06_08_000000` to `2026_06_08_001100` |
| Property | `2026_06_09_000000` to `2026_06_09_000700` |
| Listings | `2026_06_10_000000`, `2026_06_10_000100` |

All migrations have `down()` methods; profile rebuild migrations use `RebuildSchema::copySwap()` for SQLite compatibility and plain ALTER for PostgreSQL.
