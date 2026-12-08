# Domain Model: Conceptual and Logical Views

Three separate views, so the proposed model is never confused with the current schema:

| View | Diagram | Where |
|---|---|---|
| Conceptual (business entities, no attributes) | DB-01 | §2 |
| Logical (attributes, keys; three sub-diagrams) | DB-02a / b / c | §3 |
| Physical (types, indexes, FK rules) | — | `data-dictionary.md`, `physical-schema.md` |
| Domain classes (behaviour and states) | DC-01 | §5 |

## 1. Entity status

| Entity | Status | Notes |
|---|---|---|
| Workspace, User, workspace_user, roles/permissions, file_items, conversations, messages, notifications, activity_log, modules | `[EXISTING]` | Reused, never duplicated |
| Branch, branch_user | `[PHASE-1]` | Additive `code` column proposed |
| District | `[TARGET]` | Reference; maps district → branch |
| OwnerProfile, ClientProfile (+ preferred districts) | `[TARGET]` | **Profiles on `users`**, not separate user tables |
| Property, PropertyReview | `[TARGET]` | |
| Viewing, ViewingFeedback, FeedbackReason | `[TARGET]` | |
| RentalApplication, PropertyMatch | `[TARGET]` | |
| Lease, LeaseVersion, LeaseSignature | `[TARGET]` | Immutable version snapshots and exact-version signatures |
| LeaseCharge, Payment, OwnerPayout | `[TARGET]` | |
| MaintenanceRequest, MaintenanceUpdate | `[TARGET]` | |
| Inquiry | `[TARGET]` | Priority "Could" |
| Notification delivery | `[EXISTING]` | Kit `notifications`; no new table |
| Conversation context | `[TARGET]` | 3 nullable columns on existing `conversations` |

### Considered and rejected (avoid over-engineering)

| Candidate | Why rejected |
|---|---|
| Separate `owners` / `clients` user tables | Duplicates authentication; profiles on `users` reuse Fortify/2FA/verification |
| `property_availability` table | Assignment describes a status toggle, not calendars. A column suffices |
| `deposits` table | A deposit is a charge type plus receipts (ADR-009) |
| `invoices` table | `lease_charges` are the receivables; statements are generated documents |
| `staff_assignments` table | `branch_user` already exists |
| `signature_images` table | Stored in `file_items`; referenced by `lease_signatures` |
| `notifications_log` | Kit `notifications` + provider status where needed |
| `roles` per actor in new tables | Spatie roles already model permissions |
| Per-branch workspaces | ADR-001 |
| `property_images` table | `file_items` polymorphic owner |

## 2. DB-01 Conceptual ER diagram

**Purpose:** shared business vocabulary for the report and for Z.ai. **Status:** target.

```mermaid
erDiagram
    WORKSPACE ||--o{ BRANCH : "organises"
    BRANCH }o--o{ USER : "staffed by"
    BRANCH |o--o| USER : "managed by"
    BRANCH ||--o{ DISTRICT : "covers"
    USER ||--o| OWNER_PROFILE : "may be"
    USER ||--o| CLIENT_PROFILE : "may be"
    OWNER_PROFILE ||--o{ PROPERTY : "owns"
    DISTRICT ||--o{ PROPERTY : "locates"
    BRANCH ||--o{ PROPERTY : "manages"
    PROPERTY ||--o{ PROPERTY_REVIEW : "is reviewed by"
    PROPERTY ||--o{ VIEWING : "is shown in"
    CLIENT_PROFILE ||--o{ VIEWING : "attends"
    VIEWING ||--o| VIEWING_FEEDBACK : "produces"
    VIEWING_FEEDBACK }o--o{ FEEDBACK_REASON : "cites"
    CLIENT_PROFILE ||--o{ RENTAL_APPLICATION : "submits"
    PROPERTY ||--o{ RENTAL_APPLICATION : "receives"
    PROPERTY ||--o{ PROPERTY_MATCH : "is suggested in"
    CLIENT_PROFILE ||--o{ PROPERTY_MATCH : "is suggested in"
    RENTAL_APPLICATION ||--o| LEASE : "becomes"
    PROPERTY ||--o{ LEASE : "is let under"
    LEASE ||--o{ LEASE_VERSION : "has versions"
    LEASE_VERSION ||--o{ LEASE_SIGNATURE : "is signed via"
    LEASE ||--o{ LEASE_CHARGE : "bills"
    LEASE_CHARGE ||--o{ PAYMENT : "is settled by"
    LEASE ||--o{ OWNER_PAYOUT : "yields"
    PROPERTY ||--o{ MAINTENANCE_REQUEST : "needs"
    LEASE |o--o{ MAINTENANCE_REQUEST : "context of"
    MAINTENANCE_REQUEST ||--o{ MAINTENANCE_UPDATE : "tracked by"
    PROPERTY ||--o{ FILE : "has media"
    LEASE ||--o{ FILE : "has contract"
    BRANCH ||--o{ INQUIRY : "receives"
    CONVERSATION }o--o{ USER : "includes"
```

**Explanation:** The spine is `Property → Application → Lease → Charge → Payment`. Branch hangs off Property; everything downstream inherits the property's branch.
**Design decisions:** Application is mandatory before Lease (single funnel for FR-1 "match"); signatures are rows, not columns (supports versions, declines, audit).

## 3. Logical ER diagrams

Key notation: PK primary, FK foreign, UK unique. Types are logical; physical types are in the data dictionary. Existing tables are shown only as anchors.

### 3.1 DB-02a Organisation and parties

```mermaid
erDiagram
    workspaces ||--o{ branches : "has"
    branches }o--o{ users : "branch_user"
    users |o--o{ branches : "manager_id"
    branches ||--o{ districts : "covers"
    users ||--o| owner_profiles : "profile"
    users ||--o| client_profiles : "profile"
    branches ||--o{ owner_profiles : "registered at"
    branches ||--o{ client_profiles : "home branch"
    client_profiles ||--o{ client_preferred_districts : "prefers"
    districts ||--o{ client_preferred_districts : "preferred in"

    branches {
        bigint id PK
        bigint workspace_id FK
        string name
        string slug
        string code "NEW nullable"
        bool is_active
        bigint manager_id FK
    }
    districts {
        bigint id PK
        bigint workspace_id FK
        bigint branch_id FK
        string name
    }
    owner_profiles {
        bigint id PK
        bigint user_id FK "UK"
        bigint branch_id FK
        string phone
        datetime phone_verified_at
        string status
    }
    client_profiles {
        bigint id PK
        bigint user_id FK "UK"
        bigint branch_id FK
        string sex
        date date_of_birth
        decimal max_rent
        string status
        bigint managed_by_user_id FK
    }
    client_preferred_districts {
        bigint client_profile_id FK
        bigint district_id FK
    }
```

### 3.2 DB-02b Property, viewing and application

```mermaid
erDiagram
    owner_profiles ||--o{ properties : "owns"
    branches ||--o{ properties : "manages"
    districts ||--o{ properties : "locates"
    properties ||--o{ property_reviews : "reviewed"
    properties ||--o{ viewings : "shown"
    client_profiles ||--o{ viewings : "attends"
    viewings ||--o| viewing_feedback : "feedback"
    viewing_feedback ||--o{ viewing_feedback_reasons : "cites"
    feedback_reasons ||--o{ viewing_feedback_reasons : "classifies"
    properties ||--o{ rental_applications : "receives"
    client_profiles ||--o{ rental_applications : "submits"
    properties ||--o{ property_matches : "suggested"
    client_profiles ||--o{ property_matches : "suggested"
    rental_applications |o--o{ viewings : "linked"

    properties {
        bigint id PK
        string reference UK
        bigint owner_profile_id FK
        bigint branch_id FK
        bigint district_id FK
        bigint created_by_user_id FK
        bigint assigned_specialist_id FK
        string property_type
        int rooms
        string house_name
        string goalhi
        decimal monthly_rent
        string verification_status
        string availability_status
    }
    property_reviews {
        bigint id PK
        bigint property_id FK
        bigint reviewer_user_id FK
        string decision
        text notes
    }
    viewings {
        bigint id PK
        bigint branch_id FK
        bigint property_id FK
        bigint client_profile_id FK
        bigint application_id FK
        bigint escort_staff_id FK
        datetime scheduled_at
        string status
    }
    viewing_feedback {
        bigint id PK
        bigint viewing_id FK "UK"
        bool interested
        text client_comment
        text owner_summary
    }
    feedback_reasons {
        bigint id PK
        string code
        string label
        string category
    }
    viewing_feedback_reasons {
        bigint viewing_feedback_id FK
        bigint feedback_reason_id FK
    }
    rental_applications {
        bigint id PK
        bigint branch_id FK
        bigint property_id FK
        bigint client_profile_id FK
        string source
        date requested_start_date
        int requested_term_months
        string status
    }
    property_matches {
        bigint id PK
        bigint property_id FK
        bigint client_profile_id FK
        string status
    }
```

### 3.3 DB-02c Lease, finance and maintenance

```mermaid
erDiagram
    rental_applications ||--o| leases : "becomes"
    properties ||--o{ leases : "let under"
    owner_profiles ||--o{ leases : "lessor"
    client_profiles ||--o{ leases : "lessee"
    leases |o--o{ leases : "renewed_from"
    leases ||--o{ lease_versions : "has versions"
    lease_versions ||--o{ lease_signatures : "signed via"
    leases ||--o{ lease_charges : "bills"
    lease_charges ||--o{ payments : "settled by"
    payments |o--o{ payments : "reverses"
    leases ||--o{ owner_payouts : "yields"
    properties ||--o{ maintenance_requests : "needs"
    leases |o--o{ maintenance_requests : "context"
    maintenance_requests ||--o{ maintenance_updates : "tracked"

    leases {
        bigint id PK
        string lease_number UK
        bigint branch_id FK
        bigint property_id FK
        bigint owner_profile_id FK
        bigint client_profile_id FK
        bigint application_id FK "UK"
        bigint created_by_user_id FK
        bigint approved_by_user_id FK
        bigint renewed_from_lease_id FK
        int term_months
        date start_date
        date end_date
        string status
    }
    lease_versions {
        bigint id PK
        bigint lease_id FK
        int version_number
        string lease_reference
        json terms_snapshot
        bigint contract_file_item_id FK
        string document_hash
        bigint created_by_user_id FK
        datetime created_at
    }
    lease_signatures {
        bigint id PK
        bigint lease_version_id FK
        bigint signer_user_id FK
        string signer_role
        string status
        datetime signed_at
        string document_hash
        string ip_address
    }
    lease_charges {
        bigint id PK
        bigint lease_id FK
        string type
        date due_date
        decimal amount
        string status
    }
    payments {
        bigint id PK
        bigint lease_id FK
        bigint charge_id FK
        bigint branch_id FK
        string kind
        decimal amount
        date paid_on
        string receipt_number UK
        bigint reverses_payment_id FK
        bigint recorded_by_user_id FK
    }
    owner_payouts {
        bigint id PK
        bigint lease_id FK
        bigint owner_profile_id FK
        date period_month
        decimal gross_rent
        decimal management_fee
        decimal net_amount
        string status
    }
    maintenance_requests {
        bigint id PK
        bigint branch_id FK
        bigint property_id FK
        bigint lease_id FK
        bigint reported_by_user_id FK
        bigint assigned_to_user_id FK
        string priority
        string status
    }
    maintenance_updates {
        bigint id PK
        bigint maintenance_request_id FK
        bigint author_user_id FK
        string visibility
        text body
    }
```

**Design decisions across DB-02:**
- *Normalisation:* all tables aim for 3NF. Deliberate denormalisation: `branch_id` on applications, viewings, leases, payments, maintenance (fast branch scoping; kept equal to the property's branch by BR-08), `leases.owner_profile_id` (owner at signing time, history-safe if a property later changes owner), `leases.management_fee_rate` (snapshot), stored `end_date` (derived but indexed for reminders).
- *Derived, not stored:* total views, reason percentages, charge "overdue", outstanding balances.
- *History:* leases are versioned; payments are append-only; property reviews are a log.

## 4. Cross-view consistency checks

| Check | Result |
|---|---|
| Every FK in DB-02 has a data-dictionary row | Verify in review (`design-review.md` §2) |
| Entity names consistent (snake_case plural tables, PascalCase classes) | Yes |
| No new table duplicates an existing kit table | Yes |

## 5. DC-01 Domain class diagram

**Purpose:** behaviour and lifecycle ownership for developers. **Status:** target; classes named after the Phase 1 convention (`App\Domains\<Domain>\Models`).

```mermaid
classDiagram
    class Branch {
        +isActive() bool
        +managerUser() User
        +staff() Collection
    }
    class District {
        +branch() Branch
    }
    class OwnerProfile {
        +phoneVerified() bool
        +properties() Collection
    }
    class ClientProfile {
        +isMatchable() bool
        +preferredDistricts() Collection
    }
    class Property {
        +verification_status
        +availability_status
        +isListable() bool
        +completedViewingsCount() int
    }
    class PropertyLifecycle {
        <<service>>
        +submit(Property)
        +review(Property, decision, notes)
        +setAvailability(Property, status)
    }
    class RentalApplication {
        +status
        +isOpen() bool
    }
    class Viewing {
        +status
        +complete(feedback)
    }
    class Lease {
        +status
        +isLive() bool
        +computeEndDate() date
    }
    class LeaseVersion {
        +versionNumber
        +termsSnapshot
        +documentHash
        +immutable
    }
    class LeaseLifecycle {
        <<service>>
        +createFromApplication(RentalApplication, User)
        +approve(Lease, User)
        +activate(Lease)
        +terminate(Lease, reason)
    }
    class LeaseSignature {
        +status
        +signedHash
    }
    class LeaseCharge {
        +outstanding() decimal
        +isOverdue() bool
    }
    class Payment {
        +kind
        +amount
    }
    class PaymentRecorder {
        <<service>>
        +record(LeaseCharge, amount, method, User)
        +reverse(Payment, reason, User)
    }
    class MaintenanceRequest {
        +status
        +priority
    }
    class BranchAccess {
        <<service>>
        +branchIdsFor(User) array
        +canAccessBranch(User, Branch) bool
    }

    Branch "1" --> "*" District
    Branch "1" --> "*" Property
    OwnerProfile "1" --> "*" Property
    Property "1" --> "*" RentalApplication
    ClientProfile "1" --> "*" RentalApplication
    Property "1" --> "*" Viewing
    RentalApplication "1" --> "0..1" Lease
    Lease "1" --> "*" LeaseVersion
    LeaseVersion "1" --> "*" LeaseSignature
    Lease "1" --> "*" LeaseCharge
    LeaseCharge "1" --> "*" Payment
    Property "1" --> "*" MaintenanceRequest
    PropertyLifecycle ..> Property
    LeaseLifecycle ..> Lease
    PaymentRecorder ..> Payment
    BranchAccess ..> Branch
```

**Explanation:** Entities hold data and small invariants; services own transitions so rules live in one tested place. **Assumption:** class names are proposals; Z.ai should follow actual kit naming where it differs.
