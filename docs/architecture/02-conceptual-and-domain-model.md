# 02 — Global Modelling: System Context and Domain Model

**Purpose:** show the system as a whole: who uses it, which domain areas exist, what is implemented now and what is planned.
**Notation:** UML 2.5–style context diagram, concept map and class diagram, rendered with Mermaid. Crow's Foot relationship notation is used in Report C.
**Scope:** the Housing_4_Raajje workspace and the platform administration area.

---

## 1. System context diagram

**Question answered:** which actors and external systems interact with HOUSING_4_RAAJJE?

```mermaid
flowchart LR
    subgraph Actors["Human actors"]
        SA["System Administrator"]
        BM["Branch Manager"]
        ST["Property Specialist / Staff"]
        RC["Receptionist"]
        OW["Property Owner"]
        CL["Client / Tenant"]
        GU["Public visitor / Guest"]
    end

    SYS["HOUSING_4_RAAJJE<br/>Laravel + Vue web application"]

    subgraph External["External systems"]
        MAIL["SMTP / Mailpit<br/>email delivery"]
        DB["PostgreSQL<br/>(SQLite in tests)"]
        REDIS["Redis<br/>cache, queue, sessions, locks"]
        REVERB["Reverb<br/>WebSocket broadcasting"]
        SMS["SMS provider<br/>PLANNED - not chosen"]
        PAY["Payment gateway<br/>PLANNED - not chosen"]
        SIGN["E-signature provider<br/>PLANNED - not chosen"]
    end

    SA --> SYS
    BM --> SYS
    ST --> SYS
    RC --> SYS
    OW --> SYS
    CL --> SYS
    GU --> SYS

    SYS --> DB
    SYS --> REDIS
    SYS --> MAIL
    SYS --- REVERB
    SYS -. planned .-> SMS
    SYS -. planned .-> PAY
    SYS -. planned .-> SIGN
```

**Status:** Implemented for all solid links (database, Redis, mail, Reverb, Fortify auth). The three dashed links are **Planned/Unclear**: no provider is chosen and no integration code exists.
**Evidence:** `config/fortify.php`, `docker-compose.yml`, `AGENTS.md`, `docs/database_schema/SCHEMA-RECONCILIATION.md` (external provider decisions open — SMS provider: `docs/decisions/DECISIONS.md` UD-11).
**Guest note:** the assignment names six roles and does not include Guest. Public routes exist for landing, legal pages, file share links and invitation acceptance (`routes/web.php`).

---

## 2. Domain concept map

**Question answered:** which domain areas make up the business and how do they relate at a high level?

```mermaid
flowchart TB
    subgraph Impl["Implemented"]
        ID["Identity and access<br/>users, workspaces, roles, MFA"]
        ORG["Organisation<br/>branches, geography, service areas"]
        PROF["People profiles<br/>owner profiles, client profiles,<br/>identity registry, preferences"]
        PROP["Property foundation<br/>registrations, properties, units,<br/>ownerships, agreements, media"]
        LIST["Listings and availability<br/>publication and availability axes<br/>(backend only)"]
        FILES["Files and chat<br/>generic kit modules"]
        NOTIF["Notifications<br/>in-app and MJML email"]
    end

    subgraph Plan["Planned by roadmap R4-R8"]
        ACQ["Acquisition and matching<br/>inquiries, match runs, applications"]
        VIEW["Viewings and feedback"]
        LEASE["Leases and contracts"]
        FIN["Financial management<br/>rent, payments, deposits, payouts"]
        MAINT["Maintenance and mediated chat"]
    end

    ID --> ORG
    ID --> PROF
    ORG --> PROF
    PROF --> PROP
    PROP --> LIST
    LIST -. planned .-> ACQ
    ACQ -. planned .-> VIEW
    VIEW -. planned .-> LEASE
    ACQ -. planned .-> LEASE
    LEASE -. planned .-> FIN
    LEASE -. planned .-> MAINT
    PROP -. planned .-> MAINT
    PROF -. planned .-> ACQ
    ID --- FILES
    ID --- NOTIF
```

**Status:**
- Implemented: Identity, Organisation, People profiles, Property foundation.
- Partially implemented: Listings (service, model, policy, seeder, tests; no HTTP/UI).
- Planned: Acquisition, Viewings, Leases, Finance, Maintenance (roadmap R4–R8).
- The generic Files, Chat and Notifications modules are implemented but **not yet wired into** lease, payment or maintenance events.

---

## 3. Core domain class model (implemented)

**Question answered:** what are the persistent business entities, their important attributes and their associations?

**Notation:** UML class diagram (Mermaid). Methods are omitted except where behaviour is the point. Cardinalities are shown in text boxes on the relations.

```mermaid
classDiagram
    class Workspace {
        +bigint id
        +string slug
        +string name
        +string status
    }
    class User {
        +bigint id
        +string first_name
        +string last_name
        +string email
        +uuid public_id
        +timestamp email_verified_at
        +boolean is_super_admin
        +timestamp banned_at
    }
    class Branch {
        +bigint id
        +bigint workspace_id
        +string name
        +string slug
        +boolean is_active
        +bigint manager_id
    }
    class BranchServiceArea {
        +bigint id
        +bigint workspace_id
        +bigint branch_id
        +bigint island_id
    }
    class Island {
        +bigint id
        +bigint atoll_id
        +string name
        +boolean is_active
    }
    class LocalArea {
        +bigint id
        +bigint island_id
        +string name
    }
    class OwnerProfile {
        +bigint id
        +bigint workspace_id
        +bigint user_id
        +bigint branch_id
        +bigint identity_registry_id
        +string status
        +timestamp phone_verified_at
        +timestamp verified_at
        +timestamp deleted_at
    }
    class ClientProfile {
        +bigint id
        +bigint workspace_id
        +bigint user_id
        +bigint branch_id
        +bigint identity_registry_id
        +bigint managed_by_user_id
        +string status
        +timestamp phone_verified_at
        +timestamp deleted_at
    }
    class IdentityRegistry {
        +bigint id
        +bigint workspace_id
        +string document_type
        +text id_number_encrypted
        +char id_hash
        +bigint issuing_country_id
    }
    class ClientPreference {
        +bigint id
        +bigint workspace_id
        +bigint client_profile_id
        +smallint min_bedrooms
        +smallint max_bedrooms
        +decimal min_budget
        +decimal max_budget
        +boolean is_default
    }
    class PropertyRegistration {
        +bigint id
        +bigint workspace_id
        +bigint owner_profile_id
        +bigint branch_id
        +bigint island_id
        +string status
        +bigint approved_property_id
    }
    class Property {
        +bigint id
        +bigint workspace_id
        +string property_code
        +bigint property_type_id
        +bigint island_id
        +bigint local_area_id
        +bigint branch_id
        +string operational_status
    }
    class PropertyUnit {
        +bigint id
        +bigint workspace_id
        +bigint property_id
        +string unit_code
        +smallint bedrooms
        +string furnished_status
        +string operational_status
    }
    class PropertyOwnership {
        +bigint id
        +bigint workspace_id
        +bigint property_id
        +bigint owner_profile_id
        +decimal ownership_percentage
        +date valid_from
        +date valid_until
        +string verification_status
    }
    class PropertyManagementAgreement {
        +bigint id
        +bigint workspace_id
        +bigint property_id
        +bigint owner_profile_id
        +string status
        +string fee_type
        +decimal fee_value
    }
    class PropertyListing {
        +bigint id
        +bigint workspace_id
        +bigint property_id
        +bigint property_unit_id
        +bigint owner_profile_id
        +bigint branch_id
        +string listing_reference
        +decimal monthly_rent
        +string availability_status
        +string publication_status
    }

    Workspace "1" -- "0..*" Branch : contains
    Workspace "1" -- "0..*" User : membership
    Branch "1" -- "0..*" BranchServiceArea : covers
    Island "1" -- "0..*" BranchServiceArea : covered by
    Island "1" -- "0..*" LocalArea : contains
    User "1" -- "0..*" OwnerProfile : owns
    User "1" -- "0..*" ClientProfile : owns
    Branch "0..1" -- "0..*" OwnerProfile : serves
    Branch "0..1" -- "0..*" ClientProfile : serves
    IdentityRegistry "1" -- "0..1" OwnerProfile : identifies
    IdentityRegistry "1" -- "0..1" ClientProfile : identifies
    ClientProfile "1" -- "0..*" ClientPreference : defines
    ClientPreference "*" -- "*" Island : preferred
    OwnerProfile "1" -- "0..*" PropertyRegistration : submits
    PropertyRegistration "0..1" -- "1" Property : converts to
    Property "1" -- "0..*" PropertyUnit : has
    Property "1" -- "0..*" PropertyOwnership : owned through
    OwnerProfile "1" -- "0..*" PropertyOwnership : holds
    Property "1" -- "0..*" PropertyManagementAgreement : managed by
    PropertyUnit "1" -- "0..*" PropertyListing : offered as
    Property "1" -- "0..*" PropertyListing : advertised through
    OwnerProfile "1" -- "0..*" PropertyListing : offered by
```

**Implementation notes:**
- `OwnerProfile` and `ClientProfile` each have `UNIQUE(identity_registry_id)` inside their own table. One owner profile and one client profile may therefore share one identity row, which is how the seeded dual-role case works (`ProfileDemoSeeder` links Owner A's owner and client profiles to the same registry row). `App\Domains\Profiles\Models\IdentityRegistry` has both `ownerProfiles()` and `clientProfiles()` relations.
- Soft delete applies to profiles, properties, property units. No soft delete on listings (withdrawal/expiry are terminal states).
- `property_ownerships` is a dated history; there is no `owner_profile_id` on `properties`.
- `property_listings` has one listing per unit by application rule (R3 doc §3.1); no DB unique on `property_unit_id` is stated.

**Evidence:** migrations `2026_06_02_*` to `2026_06_10_*`; models in `app/Domains/Branches`, `Profiles`, `Property`, `Listings`, `Geography`.

---

## 4. State models of the implemented lifecycles

### 4.1 Property registration (ST-01) — Implemented

```mermaid
stateDiagram-v2
    [*] --> draft
    draft --> submitted : owner submits, phone-verified gate
    changes_requested --> submitted : owner resubmits, gate re-checked
    submitted --> under_review : specialist takes it
    under_review --> approved : approve, conversion transaction
    under_review --> rejected : reject with reason
    under_review --> changes_requested : request changes
    draft --> withdrawn : owner withdraws
    submitted --> withdrawn : owner withdraws
    under_review --> withdrawn : owner withdraws
    changes_requested --> withdrawn : owner withdraws
    approved --> [*]
    rejected --> [*]
    withdrawn --> [*]
```

Source: `app/Domains/Property/Services/PropertyLifecycle.php`, `docs/phases/phase_03_properties/properties.md` §4.

### 4.2 Listing publication axis — Implemented (service only)

```mermaid
stateDiagram-v2
    [*] --> draft
    draft --> pending_approval : no writer yet (R3-D5)
    draft --> published : staff publish after gate
    pending_approval --> published : staff publish after gate
    published --> suspended : suspend with reason
    suspended --> published : re-publish, gate re-checked
    published --> expired : scheduled expire
    suspended --> expired : scheduled expire
    expired --> published : re-publish, gate re-checked
    draft --> withdrawn : withdraw with reason
    pending_approval --> withdrawn : withdraw
    published --> withdrawn : withdraw
    suspended --> withdrawn : withdraw
    expired --> withdrawn : withdraw
    withdrawn --> [*]
```

The availability axis (`available → reserved → rented` and `under_maintenance`, `unavailable`) has **no writer in R3**. `reserved` belongs to planned R4, `rented`/`available` to planned R6. The model is not mass-assignable. Source: `app/Domains/Listings/Services/ListingLifecycle.php`, `docs/phases/phase_04_listings/listings.md` §4.

### 4.3 Profile lifecycle — Implemented

- Owner: `pending → active` (verify; also reinstates from `suspended`), `pending/active → suspended`.
- Client: `pending/inactive/blocked → active` (verify), `pending/active/inactive → blocked`.
- Illegal transitions raise `InvalidProfileTransition` (422).
- Verification stamps `verified_by_user_id`, `verified_at`, and `phone_verified_at` when a phone exists.

Source: `app/Domains/Profiles/Services/ProfileLifecycle.php`, `docs/phases/phase_02_profiles/profiles.md` §2.5.

---

## 5. Entity-to-assignment mapping

| Assignment feature area | Implemented entities | Planned entities |
|---|---|---|
| Identity and access | `users`, `workspaces`, `roles`, `permissions`, `workspace_user`, `user_settings`, `notifications` | — |
| Branch segmentation | `branches`, `branch_user`, `branch_service_areas`, `countries`, `atolls`, `islands`, `local_areas` | branch-level visibility policy (UD-01) |
| Owner and client management | `owner_profiles`, `client_profiles`, `identity_registry`, `client_preferences`, preference pivots | — |
| Property management | `property_types`, `property_registrations`, `property_registration_history`, `properties`, `property_units`, `property_ownerships`, `property_management_agreements`, `property_media`, `file_items` | amenities (not in scope) |
| Listings and search | `property_listings`, `listing_status_history` | HTTP/UI surface; portal search page |
| Viewings and feedback | — | `viewings`, `viewing_status_history`, `viewing_feedback_categories`, `viewing_feedback`, `viewing_feedback_reasons` |
| Applications and matching | — | `client_inquiries`, `inquiry_status_history`, `match_runs`, `property_matches`, `rental_applications`, `application_status_history` |
| Leases and sign-off | — | `leases`, `lease_status_history`, `lease_parties`, `lease_documents`, `lease_signatures` |
| Money and earnings | — | `rent_schedules`, `payments`, `payment_allocations`, `security_deposits`, `deposit_transactions`, `management_fees`, `owner_payouts`, `owner_payout_items`, `owner_payout_status_history` |
| Maintenance and communication | generic `conversations`, `messages` | `maintenance_requests`, `maintenance_status_history`, `maintenance_updates`, `maintenance_costs`, conversation extension, `notification_delivery_logs` |
