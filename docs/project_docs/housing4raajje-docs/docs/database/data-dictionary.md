# Data Dictionary

Authoritative column-level definition. Meets assignment §4B (entity, attribute, type, size, key constraints, allowed values, purpose).

**Conventions.** Types use Laravel schema-builder names. `bigint` = unsigned big integer. Enumerations are stored as `string(n)` plus an application enum and, where the engine supports it, a CHECK constraint (portable across SQLite/PostgreSQL). Money = `decimal(12,2)` in MVR. All tables have `created_at`, `updated_at` (`timestamp`, nullable) unless stated. **Scope** = how rows are isolated: **W** workspace (`workspace_id`), **B** branch (`branch_id`), **O** owner-owned, **C** client-owned. Status: `[PHASE-1]` verified by audit; `[TARGET]` proposed.

Existing kit tables (`users`, `workspaces`, `workspace_user`, `file_items`, `conversations`, `messages`, notifications, activity log, roles/permissions, modules) are documented in `architecture/baseline-existing.md`; only **changes** to them appear here.

---

## 1. Changes to existing tables

### 1.1 `users` — no new account-type column `[DECISION PENDING]`

Do not add a global `account_type` column to `users` until ADR-003 is approved. The proposed design uses normal user authentication plus workspace-scoped staff membership and separate OwnerProfile/ClientProfile records. Staff-only pickers must filter workspace membership and team-scoped roles, not infer an actor family from `account_type`.

### 1.2 `conversations` — add columns `[TARGET]`
| Column | Type | Null | Constraint | Allowed values | Description |
|---|---|---|---|---|---|
| kind | string(12) | NO | default `internal` | `internal`, `mediated` | Mediated = involves an owner or client plus ≥1 staff (BR-84) |
| context_type | string(20) | YES | index(context_type, context_id) | `property`, `application`, `lease`, `maintenance` | What the thread is about |
| context_id | bigint | YES | | | Id of the context entity |
| branch_id | bigint | YES | FK → branches, SET NULL | | Branch responsible for supervision |

### 1.3 `file_items` — new owner types `[TARGET]`
No column change. New polymorphic owner aliases: `property` (images, ownership documents), `lease` (contract PDF, signature images, statements), `maintenance_request` (photos), `payment` (proof of deposit). Each owner class implements the kit's `FileOwner` contract and delegates `canManageFiles/canViewFiles` to its policy. **Verify** how `file_items.scope/type` should tag image vs document before coding.

---

## 2. Organisation

### 2.1 `branches` `[PHASE-1]` (+ one proposed column) — scope W
| Column | Type | Null | Constraint | Allowed | Description |
|---|---|---|---|---|---|
| id | bigint | NO | PK | | |
| workspace_id | bigint | NO | FK → workspaces, CASCADE | | Tenant |
| name | string(120) | NO | UNIQUE(workspace_id,name) | | Display name |
| slug | string(120) | NO | UNIQUE(workspace_id,slug); immutable | | URL key |
| address | string(255) | YES | | | Office address |
| is_active | boolean | NO | default true | | Archive flag |
| manager_id | bigint | YES | FK → users, SET NULL; index | staff user | Branch manager (BR-04/05) |
| code | string(10) | YES | **proposed**; UNIQUE(workspace_id,code) | `B1`,`B2`,`B3` | Short code matching assignment's "Branch 1/2/3" |

### 2.2 `branch_user` `[PHASE-1]`
| Column | Type | Null | Constraint | Description |
|---|---|---|---|---|
| branch_id | bigint | NO | PK part, FK → branches CASCADE | |
| user_id | bigint | NO | PK part, FK → users CASCADE; index | Must be an internal staff workspace member (BR-06 — target invariant) |
| created_at, updated_at | timestamp | YES | | Assignment moment |

### 2.3 `districts` `[TARGET]` — scope W (reference data, Admin-managed)
| Column | Type | Null | Constraint | Allowed | Description |
|---|---|---|---|---|---|
| id | bigint | NO | PK | | |
| workspace_id | bigint | NO | FK → workspaces CASCADE | | |
| branch_id | bigint | NO | FK → branches RESTRICT | | Branch that serves this district (BR-20) |
| name | string(120) | NO | UNIQUE(workspace_id,name) | e.g. Henveiru, Hulhumalé Phase 1, Villingili | Island/ward/district |
| area | string(120) | YES | | | Island or atoll note |
| is_active | boolean | NO | default true | | |

---

## 3. Parties

### 3.1 `owner_profiles` `[TARGET]` — scope W + O
| Column | Type | Null | Constraint | Allowed | Description |
|---|---|---|---|---|---|
| id | bigint | NO | PK | | |
| workspace_id | bigint | NO | FK CASCADE | | |
| user_id | bigint | NO | FK → users RESTRICT; UNIQUE | External owner identity | Identity |
| branch_id | bigint | NO | FK → branches RESTRICT | | Registering branch (BR-18) |
| id_type | string(15) | NO | CHECK | `national_id`, `passport` | AR-03 |
| id_number | text | NO | **encrypted cast** | | National ID/passport (NFR-S02) |
| id_number_hash | char(64) | NO | UNIQUE(workspace_id,id_number_hash) | SHA-256 (peppered) | Blind index for uniqueness (BR-16) |
| phone | string(20) | NO | | E.164 style | Contact |
| phone_verified_at | timestamp | YES | | | Required before submitting property (BR-14) |
| bank_name | string(120) | YES | | | Payout details |
| bank_account_name | string(120) | YES | | | |
| bank_account_number | text | YES | **encrypted cast** | | |
| status | string(15) | NO | default `pending`; CHECK | `pending`, `active`, `suspended` | |
| verified_by_user_id | bigint | YES | FK → users SET NULL | | Staff who verified identity |
| verified_at | timestamp | YES | | | |
| deleted_at | timestamp | YES | soft delete | | Personal-data policy UD-14 |

### 3.2 `client_profiles` `[TARGET]` — scope W + C
| Column | Type | Null | Constraint | Allowed | Description |
|---|---|---|---|---|---|
| id | bigint | NO | PK | | |
| workspace_id | bigint | NO | FK CASCADE | | |
| user_id | bigint | NO | FK RESTRICT; UNIQUE | External client identity | |
| branch_id | bigint | NO | FK RESTRICT | | Home branch for relationship management |
| managed_by_user_id | bigint | YES | FK → users SET NULL | staff | Relationship staff (AR-33) |
| sex | string(10) | NO | CHECK | `male`, `female` | AR-04. **Never used in matching/decisions (BR-15)** |
| date_of_birth | date | NO | App validation: age ≥ 18 (a DB CHECK cannot reference "today") | | AR-04 |
| id_type / id_number / id_number_hash | as 3.1 | NO | | | Needed for lease parties |
| phone, phone_verified_at | as 3.1 | | | | |
| current_address | string(255) | YES | | | "Current contact information" |
| max_rent | decimal(12,2) | YES | CHECK > 0 | | Matchmaker input (AR-19) |
| min_rooms | tinyint | YES | CHECK 1–20 | | Optional matcher input |
| status | string(15) | NO | default `pending` | `pending`, `active`, `inactive`, `blocked` | |
| verified_by_user_id, verified_at | | YES | | | |
| deleted_at | timestamp | YES | | | |

### 3.3 `client_preferred_districts` `[TARGET]`
| Column | Type | Null | Constraint | Description |
|---|---|---|---|---|
| client_profile_id | bigint | NO | PK part, FK CASCADE | |
| district_id | bigint | NO | PK part, FK CASCADE | Preferred area (AR-19) |

### 3.4 `identity_registry` `[TARGET]`
| Column | Type | Null | Constraint | Description |
|---|---|---|---|---|
| id | bigint | NO | PK | |
| workspace_id | bigint | NO | FK CASCADE | Tenant scope |
| document_type | string(15) | NO | CHECK `national_id`,`passport` | |
| normalized_identity | char(64) | NO | | Hash or blind index of the normalised identity; never store raw value here |
| owner_profile_id | bigint | YES | FK RESTRICT | At most one identity owner association |
| client_profile_id | bigint | YES | FK RESTRICT | At most one identity client association |
UNIQUE(workspace_id, document_type, normalized_identity). Exactly one of `owner_profile_id` and `client_profile_id` must be set. This shared registry prevents a national identity from being registered once in OwnerProfile and again in ClientProfile.

---

## 4. Properties

### 4.1 `properties` `[TARGET]` — scope W + B + O
| Column | Type | Null | Constraint | Allowed | Description |
|---|---|---|---|---|---|
| id | bigint | NO | PK | | |
| workspace_id | bigint | NO | FK CASCADE | | |
| reference | string(20) | NO | UNIQUE(workspace_id,reference) | e.g. `H4R-ML-00012` | Human code ("APT Y") |
| owner_profile_id | bigint | NO | FK RESTRICT | | Owner |
| branch_id | bigint | NO | FK RESTRICT; index | | Derived from district (BR-20) |
| district_id | bigint | NO | FK RESTRICT | | |
| created_by_user_id | bigint | NO | FK RESTRICT | | Owner user or staff entering it (AR-33) |
| assigned_specialist_id | bigint | YES | FK SET NULL | staff | Responsible specialist |
| property_type | string(20) | NO | CHECK | `flat`, `apartment` | AR-07 |
| rooms | tinyint | NO | CHECK 1–20 | | Room count |
| house_name | string(120) | NO | | | House/plot name |
| goalhi | string(120) | YES | | | Street/lane |
| address_notes | string(255) | YES | | | Landmarks, floor |
| monthly_rent | decimal(12,2) | NO | CHECK > 0 | | Target rent (MVR) |
| furnishing_notes | text | YES | | | "Furnished" details |
| description | text | YES | | | |
| verification_status | string(20) | NO | default `draft` | `draft`,`submitted`,`under_review`,`changes_requested`,`approved`,`rejected`,`archived` | ST-01 |
| availability_status | string(20) | NO | default `available` | `available`,`rented`,`under_maintenance` | ST-02 (meaningful when approved) |
| listed_at | timestamp | YES | | | First approval |
| deleted_at | timestamp | YES | soft delete | | BR-27 |

Indexes: `(workspace_id, branch_id, verification_status, availability_status)`, `(district_id, monthly_rent)`, `(owner_profile_id)`.

### 4.2 `property_reviews` `[TARGET]` — scope B (via property)
| Column | Type | Null | Constraint | Allowed | Description |
|---|---|---|---|---|---|
| id | bigint | NO | PK | | |
| property_id | bigint | NO | FK CASCADE; index(property_id, decided_at) | | |
| reviewer_user_id | bigint | NO | FK RESTRICT | staff | |
| decision | string(20) | NO | CHECK | `approved`,`rejected`,`changes_requested` | |
| checklist | json | YES | | | Compliance checks (documents present, photos, rent sanity) |
| notes | text | YES | required unless approved (BR-22) | | |
| decided_at | timestamp | NO | | | |

---

## 5. Discovery, viewings, applications

### 5.1 `feedback_reasons` `[TARGET]` — reference, scope W
| Column | Type | Null | Constraint | Allowed | Description |
|---|---|---|---|---|---|
| id | bigint | NO | PK | | |
| workspace_id | bigint | NO | FK CASCADE | | |
| code | string(40) | NO | UNIQUE(workspace_id,code) | `too_expensive`,`too_far`,`too_small`,`condition_poor`,`not_furnished_enough`,`noisy_area`,`other`,`interested` (seed) | Machine key |
| label | string(120) | NO | | e.g. "Little expensive", "Too far from work/school" | Shown in charts |
| category | string(15) | NO | CHECK | `pricing`,`location`,`condition`,`size`,`other`,`positive` | Chart grouping (AR-12) |
| is_active | boolean | NO | default true | | |
| sort_order | smallint | NO | default 0 | | |

### 5.2 `viewings` `[TARGET]` — scope W + B
| Column | Type | Null | Constraint | Allowed | Description |
|---|---|---|---|---|---|
| id | bigint | NO | PK | | |
| workspace_id, branch_id | bigint | NO | FK | | branch = property's (BR-08) |
| property_id | bigint | NO | FK RESTRICT | | |
| client_profile_id | bigint | NO | FK RESTRICT | | |
| application_id | bigint | YES | FK SET NULL | | Optional link |
| requested_by_user_id | bigint | YES | FK SET NULL | | Client or receptionist |
| scheduled_by_user_id | bigint | YES | FK SET NULL | staff | |
| escort_staff_id | bigint | YES | FK SET NULL | staff of branch (BR-42) | "Verified by Staff" (AR table in assignment) |
| scheduled_at | timestamp | YES | | future (BR-41) | |
| status | string(15) | NO | default `requested` | `requested`,`scheduled`,`completed`,`cancelled`,`no_show` | ST-04 |
| completed_at | timestamp | YES | | | |
| cancel_reason | string(255) | YES | | | |

Indexes: `(branch_id, status, scheduled_at)`, `(property_id, status)`, `(client_profile_id)`, `(escort_staff_id, scheduled_at)`.

### 5.3 `viewing_feedback` `[TARGET]`
| Column | Type | Null | Constraint | Description |
|---|---|---|---|---|
| id | bigint | NO | PK | |
| viewing_id | bigint | NO | FK CASCADE; **UNIQUE** | One feedback per viewing |
| interested | boolean | NO | | Client interest outcome (BR-44) |
| client_comment | text | YES | **staff-only** | Verbatim qualitative comment (AR-20) |
| owner_summary | text | YES | owner-visible | Staff-written anonymised note (AR-12) |
| recorded_by_user_id | bigint | NO | FK RESTRICT | |

### 5.4 `viewing_feedback_reasons` `[TARGET]`
| Column | Type | Constraint | Description |
|---|---|---|---|
| viewing_feedback_id | bigint | PK part, FK CASCADE | |
| feedback_reason_id | bigint | PK part, FK RESTRICT | Standardised reason (many per feedback) |

### 5.5 `rental_applications` `[TARGET]` — scope W + B + C
| Column | Type | Null | Constraint | Allowed | Description |
|---|---|---|---|---|---|
| id | bigint | NO | PK | | |
| workspace_id, branch_id | bigint | NO | FK | | |
| property_id | bigint | NO | FK RESTRICT | | |
| client_profile_id | bigint | NO | FK RESTRICT | | |
| source | string(15) | NO | | `client_portal`,`staff_match`,`walk_in` | |
| requested_start_date | date | NO | ≥ today at creation | | |
| requested_term_months | smallint | NO | CHECK within settings bounds | 1–120 (setting) | AR-15 |
| message | text | YES | | | |
| status | string(15) | NO | default `submitted` | `submitted`,`under_review`,`approved`,`rejected`,`not_selected`,`withdrawn`,`converted` | ST-03 |
| reviewed_by_user_id | bigint | YES | FK SET NULL | | |
| reviewed_at | timestamp | YES | | | |
| decision_reason | string(255) | YES | | | |

Partial UNIQUE `(client_profile_id, property_id) WHERE status IN ('submitted','under_review','approved')` (BR-33).

### 5.6 `property_matches` `[TARGET]`
| Column | Type | Null | Constraint | Allowed | Description |
|---|---|---|---|---|---|
| id | bigint | NO | PK | | |
| workspace_id, branch_id | bigint | NO | FK | | |
| property_id | bigint | NO | FK CASCADE | | |
| client_profile_id | bigint | NO | FK CASCADE | | |
| status | string(15) | NO | default `suggested` | `suggested`,`contacted`,`dismissed`,`converted` | |
| matched_at | timestamp | NO | | | |
| actioned_by_user_id / actioned_at | | YES | | | |
UNIQUE(property_id, client_profile_id). Criteria never include sex/DOB (BR-15).

---

## 6. Leasing

### 6.1 `leases` `[TARGET]` — scope W + B
| Column | Type | Null | Constraint | Allowed | Description |
|---|---|---|---|---|---|
| id | bigint | NO | PK | | |
| workspace_id, branch_id | bigint | NO | FK | | |
| lease_number | string(30) | NO | UNIQUE(workspace_id,lease_number) | e.g. `H4R-L-2027-0001` | |
| property_id | bigint | NO | FK RESTRICT | | |
| owner_profile_id | bigint | NO | FK RESTRICT | | Owner at creation (history-safe) |
| client_profile_id | bigint | NO | FK RESTRICT | | |
| application_id | bigint | NO | FK RESTRICT; UNIQUE | | Source application (BR-50) |
| created_by_user_id | bigint | NO | FK RESTRICT | staff | **Executing staff (FR-1)** |
| approved_by_user_id / approved_at | | YES | FK | manager/admin | BR-52 |
| renewed_from_lease_id | bigint | YES | self FK SET NULL | | BR-59 |
| term_months | smallint | NO | CHECK ≥ 1 | | AR-15 |
| start_date | date | NO | | | Rent start (AR-24) |
| end_date | date | NO | CHECK ≥ start_date | computed (BR-53) | |
| currency | char(3) | NO | default `MVR` | | UD-13 |
| status | string(25) | NO | default `draft` | `draft`,`pending_approval`,`awaiting_signatures`,`active`,`expired`,`terminated`,`cancelled` | ST-05 |
| council_registration_ref | string(60) | YES | | | UD-10 |
| council_registered_on | date | YES | | | |
| activated_at, terminated_at | timestamp | YES | | | |
| termination_reason | string(255) | YES | | | BR-58 |
| renewal_reminder_sent_at | timestamp | YES | | | Dedupe (BR-85); extend to JSON if two reminders tracked separately |

Partial UNIQUE `(property_id) WHERE status IN ('awaiting_signatures','active')` (BR-54). Index `(branch_id, status, end_date)`.

### 6.2 `lease_versions` `[TARGET]`
| Column | Type | Null | Constraint | Allowed | Description |
|---|---|---|---|---|---|
| id | bigint | NO | PK | | |
| lease_id | bigint | NO | FK RESTRICT | | |
| version_number | smallint | NO | | ≥ 1 | Immutable sequential version |
| lease_reference | string(30) | NO | | | Stable reference at this version |
| terms_snapshot | jsonb | NO | | | Exact rent, deposit, advance, term and clauses |
| contract_file_item_id | bigint | YES | FK SET NULL | | Generated contract for this exact version |
| document_hash | char(64) | NO | | SHA-256 | Integrity hash for the signed document |
| created_by_user_id | bigint | NO | FK RESTRICT | | Creator |
| created_at | timestamp | NO | | | Creation time |
UNIQUE(lease_id, version_number).

### 6.3 `lease_signatures` `[TARGET]`
| Column | Type | Null | Constraint | Allowed | Description |
|---|---|---|---|---|---|
| id | bigint | NO | PK | | |
| lease_version_id | bigint | NO | FK RESTRICT | | Exact immutable version being signed |
| signer_user_id | bigint | NO | FK RESTRICT | owner/client user | Must match lease party |
| signer_role | string(10) | NO | CHECK | `owner`,`client` | |
| status | string(10) | NO | default `pending` | `pending`,`signed`,`declined`,`voided` | |
| signed_at | timestamp | YES | | | |
| method | string(15) | YES | | `typed_name`,`drawn` | |
| typed_name | string(160) | YES | | | |
| signature_file_item_id | bigint | YES | FK SET NULL | | Drawn image |
| document_hash | char(64) | NO | | | Must equal `lease_versions.document_hash` |
| consent_text_version | string(20) | YES | | | Wording shown |
| ip_address | string(45) | YES | | | IPv4/IPv6 |
| user_agent | string(255) | YES | | | |
| decline_reason | string(255) | YES | | | |
UNIQUE(lease_version_id, signer_role).

---

## 7. Finance

### 7.1 `lease_charges` `[TARGET]` — receivables
| Column | Type | Null | Constraint | Allowed | Description |
|---|---|---|---|---|---|
| id | bigint | NO | PK | | |
| workspace_id | bigint | NO | FK | | |
| lease_id | bigint | NO | FK RESTRICT | | |
| type | string(20) | NO | CHECK | `security_deposit`,`advance_rent`,`monthly_rent`,`other` | BR-70 |
| period_start / period_end | date | YES | | | For monthly rent |
| due_date | date | NO | | | |
| amount | decimal(12,2) | NO | CHECK > 0 | | |
| voided_at | timestamp | YES | | | Null = active; no stored balance/status column |
| void_reason | string(255) | YES | | | |
UNIQUE(lease_id, type, period_start). Index `(lease_id, due_date)`, `(due_date, voided_at)`. `paid`, `partially_paid` and `overdue` are derived from receipts and due date, not stored.

### 7.2 `payments` `[TARGET]` — append-only (no UPDATE/DELETE in app; NFR-D01)
| Column | Type | Null | Constraint | Allowed | Description |
|---|---|---|---|---|---|
| id | bigint | NO | PK | | |
| workspace_id, branch_id | bigint | NO | FK | | |
| lease_id | bigint | NO | FK RESTRICT | | |
| charge_id | bigint | YES | FK RESTRICT | | Null for refunds not tied to a charge |
| kind | string(10) | NO | CHECK | `receipt`,`refund`,`reversal` | |
| amount | decimal(12,2) | NO | CHECK > 0 | | Always positive; `kind` gives direction |
| method | string(20) | NO | CHECK | as lease methods | AR-22 |
| reference | string(80) | YES | | | Bank slip/transfer ref |
| paid_on | date | NO | | | |
| recorded_by_user_id | bigint | NO | FK RESTRICT | | |
| reverses_payment_id | bigint | YES | self FK RESTRICT | | Set when kind=`reversal` |
| receipt_number | string(30) | NO | UNIQUE(workspace_id,receipt_number) | | Sequential |
| proof_file_item_id | bigint | YES | FK SET NULL | | Deposit slip |
| notes | string(255) | YES | | | |

### 7.3 `owner_payouts` `[TARGET]`
| Column | Type | Null | Constraint | Allowed | Description |
|---|---|---|---|---|---|
| id | bigint | NO | PK | | |
| workspace_id, branch_id | bigint | NO | FK | | |
| owner_profile_id | bigint | NO | FK RESTRICT | | |
| property_id, lease_id | bigint | NO | FK RESTRICT | | |
| period_month | date | NO | first day of month | | |
| gross_rent | decimal(12,2) | NO | ≥ 0 | | Rent receipts in period (cash basis, UD-03) |
| management_fee_rate | decimal(5,2) | NO | | | Copied from lease |
| management_fee | decimal(12,2) | NO | ≥ 0 | | gross × rate |
| net_amount | decimal(12,2) | NO | | | gross − fee |
| status | string(15) | NO | default `calculated` | `calculated`,`approved`,`paid`,`void` | |
| approved_by_user_id | bigint | YES | FK | | |
| paid_on | date | YES | | | |
| payout_reference | string(80) | YES | | | |
| statement_file_item_id | bigint | YES | FK | | Downloadable statement (AR-13) |
UNIQUE(lease_id, period_month).

---

## 8. Maintenance and inquiries

### 8.1 `maintenance_requests` `[TARGET]` — scope W + B
| Column | Type | Null | Constraint | Allowed | Description |
|---|---|---|---|---|---|
| id | bigint | NO | PK | | |
| workspace_id, branch_id | bigint | NO | FK | | |
| property_id | bigint | NO | FK RESTRICT | | |
| lease_id | bigint | YES | FK SET NULL | | Active lease context |
| reported_by_user_id | bigint | NO | FK RESTRICT | client/owner/staff | |
| category | string(20) | NO | CHECK | `plumbing`,`electrical`,`appliance`,`structural`,`furniture`,`other` | |
| priority | string(10) | NO | default `normal` | `low`,`normal`,`high`,`urgent` | |
| title | string(160) | NO | | | |
| description | text | NO | | | |
| status | string(15) | NO | default `submitted` | `submitted`,`triaged`,`assigned`,`in_progress`,`resolved`,`closed`,`cancelled` | ST-07 |
| assigned_to_user_id | bigint | YES | FK SET NULL | staff | |
| triaged_at, resolved_at, closed_at | timestamp | YES | | | |
| resolution_notes | text | YES | | | |

### 8.2 `maintenance_updates` `[TARGET]`
| Column | Type | Null | Constraint | Allowed | Description |
|---|---|---|---|---|---|
| id | bigint | NO | PK | | |
| maintenance_request_id | bigint | NO | FK CASCADE | | |
| author_user_id | bigint | NO | FK RESTRICT | | |
| visibility | string(10) | NO | default `public` | `public`,`internal` | BR-82 |
| from_status / to_status | string(15) | YES | | | Transition log |
| body | text | NO | | | |

### 8.3 `inquiries` `[TARGET]` (priority Could)
| Column | Type | Null | Constraint | Allowed | Description |
|---|---|---|---|---|---|
| id | bigint | NO | PK | | |
| workspace_id, branch_id | bigint | NO | FK | | |
| contact_name | string(120) | NO | | | |
| contact_phone | string(20) | YES | | | |
| contact_email | string(190) | YES | | | |
| source | string(15) | NO | | `phone`,`walk_in`,`web`,`other` | |
| subject | string(160) | NO | | | |
| message | text | YES | | | |
| status | string(15) | NO | default `new` | `new`,`routed`,`resolved`,`closed` | |
| assigned_to_user_id | bigint | YES | FK SET NULL | staff | Routing (AR-32) |
| created_by_user_id | bigint | YES | FK SET NULL | | |
| client_profile_id, property_id | bigint | YES | FK SET NULL | | Links once known |

---

## 9. Settings (stored in the kit's app-settings, no new table) `[TARGET]`

| Key | Default | Used by |
|---|---|---|
| `lease.term_min_months` / `lease.term_max_months` | 1 / 120 | BR-53 |
| `lease.management_fee_default_rate` | to be set by business (UD-03) | BR-75 |
| `lease.renewal_reminder_days` | `[60,30]` | BR-85 |
| `application.max_open_per_client` | 5 | BR-32 |
| `feedback.min_responses_for_chart` | 3 | BR-46 |
