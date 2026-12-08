# Workflows, Sequences and Lifecycles

All diagrams `[TARGET]` except WF-11 (`[PHASE-1]`). Swimlanes are drawn as Mermaid subgraphs. Rule IDs → `requirements/business-rules.md`.

| Group | IDs |
|---|---|
| Activity diagrams | WF-01 … WF-11 |
| Sequence diagrams | SEQ-01 … SEQ-06 |
| State diagrams | ST-01 … ST-08 |

---

## 1. Activity diagrams

### WF-01 Owner registration
**Purpose:** onboard an owner with verified identity and phone. **Related:** UC-03, FR-02/08, BR-10..16.
```mermaid
flowchart TD
    subgraph Owner
        A([Start]) --> B[Fill account and profile form]
        B --> H[Verify email]
        H --> I[Enter phone OTP]
    end
    subgraph System
        B --> C{Valid and ID hash unique?}
        C -- no --> B
        C -- yes --> D[Create user owner and profile pending]
        D --> E[Send email verification]
        I --> J[Mark phone verified]
    end
    subgraph Staff
        J --> K[Review identity details]
        K --> L{Identity OK?}
        L -- no --> M[Suspend or request correction]
        L -- yes --> N[Set profile active]
    end
    N --> Z([Owner may submit properties])
```
**Assumptions:** phone OTP needs an SMS provider (ADR-013); until then staff verify by call and set `phone_verified_at` manually.

### WF-02 Client registration
**Related:** UC-04, FR-02/09, BR-15..17.
```mermaid
flowchart TD
    subgraph Client
        A([Start]) --> B[Fill account and profile - sex, DOB, max rent, districts]
        B --> H[Verify email and phone]
    end
    subgraph System
        B --> C{Registration validation complete; age rule PENDING CONFIRMATION PC-01?}
        C -- no --> B
        C -- yes --> D[Create user client and profile pending]
        D --> E[Notify home-branch queue]
    end
    subgraph Staff
        H --> F[Receptionist or specialist checks profile]
        F --> G{Approved?}
        G -- yes --> I[Profile active and matchable]
        G -- no --> J[Block or request correction]
    end
```

### WF-03 Property registration and verification
**Related:** UC-05/06, FR-12..17, BR-20..28.
```mermaid
flowchart TD
    subgraph Owner
        A([Start]) --> B[Fill apartment form and upload media]
        B --> C{Submit?}
        C -- save draft --> B
        R[Edit as requested] --> B
    end
    subgraph System
        C -- submit --> D[Derive branch from district]
        D --> E[Generate reference and tag owner phone]
        E --> F[Status submitted - branch queue]
        S[Run matchmaker and notify owner]
    end
    subgraph Reviewer["Branch reviewer"]
        F --> G[Take item - under review]
        G --> H{Decision}
        H -- request changes --> I[Status changes requested with notes]
        H -- reject --> J[Status rejected with notes]
        H -- approve --> K[Status approved - listed]
    end
    I --> R
    K --> S
```

### WF-04 Property discovery, search and match
**Related:** UC-08/21, FR-18/21, BR-15/23/30/31.
```mermaid
flowchart TD
    subgraph Client
        A([Open search]) --> B[Set rooms, max rent, district]
        B --> V[Browse results]
        V --> W{Interested?}
        W -- apply --> X[Go to WF-05]
        W -- view first --> Y[Request viewing - WF-06]
    end
    subgraph System
        B --> C[Query approved and available only]
        C --> V
        M[On property approval or client change] --> N[Select clients with max rent and district fit]
        N --> O[Store property_matches suggested]
    end
    subgraph Specialist
        O --> P[Review suggestions]
        P --> Q{Contact client?}
        Q -- yes --> R[Create application source staff_match]
        Q -- no --> T[Dismiss]
    end
```
**Design note:** the matcher uses only rent, rooms and district. Sex and DOB are excluded (BR-15).

### WF-05 Rental application
**Related:** UC-09/10, BR-32..36.
```mermaid
flowchart TD
    subgraph Client
        A([Apply]) --> B[Enter start date and term]
        W[Withdraw] --> X[Status withdrawn]
    end
    subgraph System
        B --> C{Open application exists or cap reached?}
        C -- yes --> D[Block with message]
        C -- no --> E[Create submitted in property branch queue]
    end
    subgraph Staff
        E --> F[Review]
        F --> G{Decision}
        G -- reject --> H[Rejected with reason]
        G -- approve --> I[Approved - create lease enabled]
    end
    I --> J([To WF-07])
```

### WF-06 Viewing appointment and feedback
**Related:** UC-11, BR-40..46.
**Relationship:** a viewing is for the exact property and may optionally be linked to a rental application. It is not the parent of an application; an approved application may lead to a viewing, and one or both workflows may be staff-managed.
```mermaid
flowchart TD
    subgraph Client
        A([Request viewing]) --> B[Preferred times]
    end
    subgraph Reception["Receptionist or specialist"]
        B --> C[Confirm date and assign escort]
        C --> D{Escort free and property listable?}
        D -- no --> C
        D -- yes --> E[Status scheduled and notify]
    end
    subgraph Escort["Escorting staff"]
        E --> F[Attend viewing]
        F --> G{Outcome}
        G -- no show --> H[Status no show]
        G -- cancelled --> I[Status cancelled with reason]
        G -- held --> J[Record reasons, interest, comment, owner summary]
        J --> K[Status completed]
    end
    subgraph System
        K --> L[Increase owner total views and update charts]
    end
```

### WF-07 Lease creation, approval and signing
**Related:** UC-13/14, BR-50..57.
```mermaid
flowchart TD
    subgraph Specialist
        A([Approved application]) --> B[Enter term, rent, deposit, advance, method]
        B --> C[Submit for approval]
    end
    subgraph Manager["Branch manager"]
        C --> D{Approve?}
        D -- return --> B
        D -- approve --> E[Freeze terms]
    end
    subgraph System
        E --> F[Create immutable lease_version, generate PDF and SHA-256 hash]
        F --> G[Status awaiting signatures - notify parties]
        N{Both signed current version?} -- yes --> O[Activate lease]
        O --> P[Property rented, charges generated, other applications not selected]
    end
    subgraph Parties["Owner and client"]
        G --> H[Read contract and consent]
        H --> I{Sign or decline}
        I -- sign --> J[Record signature against lease_version_id with hash, time, IP]
        J --> N
        I -- decline --> K[Notify manager]
    end
    subgraph Change
        Q[Terms edited after freeze] --> R[Version up, signatures voided, back to draft]
    end
    K --> B
    R --> B
```

### WF-08 Rent payments, deposits and payouts
**Related:** UC-15/16, BR-70..77.
```mermaid
flowchart TD
    subgraph System
        A([Lease active]) --> B[Generate deposit, advance and monthly charges]
        L[Month end] --> M[Calculate payout gross minus fee]
    end
    subgraph Client
        B --> C[Pay by bank deposit or transfer]
    end
    subgraph Staff["Specialist or manager"]
        C --> D[Record payment with reference and proof]
        D --> E{Amount within outstanding?}
        E -- no --> F[Reject]
        E -- yes --> G[Create receipt row and notify]
        H[Mistake found] --> I[Create reversal row then new receipt]
        M --> N[Approve payout]
        N --> O[Pay owner and attach statement]
    end
    subgraph Owner
        O --> P[See earnings and download statement]
    end
```

### WF-09 Maintenance request
**Related:** UC-17, BR-80..83.
```mermaid
flowchart TD
    subgraph Reporter["Client or owner"]
        A([Report issue]) --> B[Category, priority, description, photos]
        R[Confirm fixed] --> S[Closed]
        T[Not fixed] --> I
    end
    subgraph System
        B --> C[Create submitted and notify branch staff and owner]
    end
    subgraph Staff
        C --> D[Triage]
        D --> E{Valid?}
        E -- no --> F[Cancelled with reason]
        E -- yes --> G[Assign staff]
        G --> H[Work in progress with updates]
        H --> I[Resolved with notes]
    end
    I --> R
    I --> T
```

### WF-10 Notifications and communication
**Related:** UC-18/19, BR-84/85.
```mermaid
flowchart LR
    E1[Payment recorded] --> N[Notification service]
    E2[Maintenance submitted] --> N
    E3[Scheduler: lease ends in 60 or 30 days] --> D{Already sent?}
    D -- no --> N
    D -- yes --> X[Skip]
    N --> Q[Queue]
    Q --> C1[In-app]
    Q --> C2[Email]
    Q --> C3[SMS when provider configured]
    C1 & C2 & C3 --> L[Delivery result logged]
```

### WF-11 Staff and branch management `[PHASE-1]` + target additions
```mermaid
flowchart TD
    A([Admin or manager]) --> B[Open Branches]
    B --> C{Action}
    C -- create or edit --> D[Validate name and slug unique per workspace]
    C -- assign staff --> E{Staff account and workspace member?}
    E -- no --> F[Reject]
    E -- yes --> G[Attach to branch_user]
    C -- set manager --> H[Auto-attach as staff then set manager_id]
    C -- archive --> I[is_active false - history kept]
    C -- delete --> J{Districts or properties reference it?}
    J -- yes --> K[Block - archive instead]
    J -- no --> L[Delete and cascade pivot rows]
    D & G & H & I & L --> M[Log activity and broadcast change]
```
The "staff account" check and the delete-blocking are **target additions** (BR-06, RESTRICT FKs).

---

## 2. Sequence diagrams

### SEQ-01 Property submission and branch assignment
```mermaid
sequenceDiagram
    actor Owner
    participant UI as Portal page
    participant C as PropertyController
    participant P as PropertyPolicy
    participant S as PropertyLifecycle
    participant D as Database
    participant N as Notifications
    Owner->>UI: submit form
    UI->>C: POST /portal/properties
    C->>P: authorize create
    P-->>C: allowed if owner active and phone verified
    C->>S: submit(data, owner)
    S->>D: load district and branch
    S->>D: insert property submitted, reference, branch_id
    S->>N: notify branch reviewers
    S-->>C: property
    C-->>UI: redirect with status badge
```

### SEQ-02 Viewing completion with feedback
```mermaid
sequenceDiagram
    actor Escort as Escorting staff
    participant C as ViewingController
    participant P as ViewingPolicy
    participant S as ViewingLifecycle
    participant D as Database
    Escort->>C: PATCH viewing complete with feedback
    C->>P: authorize complete - staff of branch and is escort
    P-->>C: allowed
    C->>S: complete(viewing, feedback)
    S->>S: check status scheduled and feedback present
    S->>D: begin transaction
    S->>D: insert viewing_feedback and reasons
    S->>D: update viewing completed_at, status completed
    S->>D: commit
    S-->>C: ok
    C-->>Escort: success - owner view count includes it
```

### SEQ-03 Lease signing
```mermaid
sequenceDiagram
    actor Party as Owner or client
    participant C as SignatureController
    participant P as LeasePolicy
    participant S as SignatureService
    participant L as LeaseLifecycle
    participant D as Database
    Party->>C: POST sign lease with consent and signature
    C->>P: authorize sign - is party and lease awaiting signatures
    P-->>C: allowed
    C->>S: sign(current lease version, user, input, ip, agent)
    S->>D: check hash equals lease_versions.document_hash
    S->>D: insert signature with lease_version_id
    S->>L: tryActivate(lease)
    alt both parties signed current version
        L->>D: set lease active, property rented, generate charges
        L-->>S: activated
    else waiting for other party
        L-->>S: pending
    end
    S-->>C: result
    C-->>Party: confirmation
```

### SEQ-04 Payment recording and notification
```mermaid
sequenceDiagram
    actor Staff
    participant C as PaymentController
    participant P as PaymentPolicy
    participant R as PaymentRecorder
    participant D as Database
    participant Q as Queue
    Staff->>C: POST payment for charge
    C->>P: authorize record - branch staff with finance permission
    P-->>C: allowed
    C->>R: record(charge, amount, method, ref)
    R->>D: lock charge row
    R->>R: amount not above outstanding
    R->>D: insert payment receipt with receipt_number
    R->>D: derive charge balance and status from receipts and reversals
    R->>Q: dispatch PaymentRecorded notification
    R-->>C: payment
    C-->>Staff: receipt shown
    Q-->>Staff: email or SMS to client and owner
```

### SEQ-05 Owner dashboard data path
```mermaid
sequenceDiagram
    actor Owner
    participant C as OwnerPropertyController
    participant P as PropertyPolicy
    participant Q as OwnerInsightsQuery
    participant D as Database
    Owner->>C: GET property dashboard
    C->>P: authorize view - owner_profile.user_id equals auth id
    P-->>C: allowed
    C->>Q: insights(property)
    Q->>D: count completed viewings
    Q->>D: group reasons over feedback rows
    Q->>D: select dates and owner_summary only
    Q-->>C: anonymised aggregates
    C-->>Owner: Inertia props without client identities or raw comments
```

### SEQ-06 Authorization decision chain
```mermaid
sequenceDiagram
    actor U as User
    participant M as Middleware
    participant Pol as Policy
    participant BA as BranchAccess
    participant Ctl as Controller
    U->>M: request with route model
    M->>M: auth, verified, MFA, ResolveWorkspace, staff role or external profile
    M->>Pol: authorize ability on model
    Pol->>Pol: permission via Spatie team role
    Pol->>BA: branch ids for user
    BA-->>Pol: all if admin else branch_user and managed
    Pol->>Pol: model.branch_id in set, or ownership match
    alt allowed
        Pol-->>Ctl: proceed
    else denied
        Pol-->>U: 403 and authorization failure logged
    end
```

---

## 3. State diagrams

### ST-01 Property verification
```mermaid
stateDiagram-v2
    [*] --> draft
    draft --> submitted: owner submits
    submitted --> under_review: reviewer takes
    under_review --> approved: approve
    under_review --> rejected: reject with notes
    under_review --> changes_requested: request changes
    changes_requested --> submitted: owner resubmits
    approved --> under_review: structural edit
    draft --> archived: owner withdraws
    approved --> archived: owner withdraws and no live lease
    rejected --> [*]
    archived --> [*]
```

### ST-02 Property availability (meaningful when approved)
```mermaid
stateDiagram-v2
    [*] --> available
    available --> under_maintenance: owner toggles
    under_maintenance --> available: owner toggles
    available --> rented: lease activated - system only
    rented --> available: lease ended or terminated - system
```

### ST-03 Rental application
```mermaid
stateDiagram-v2
    [*] --> submitted
    submitted --> under_review: staff opens
    under_review --> approved
    under_review --> rejected
    submitted --> withdrawn: client
    under_review --> withdrawn: client
    approved --> withdrawn: client before signing
    approved --> converted: lease activated
    submitted --> not_selected: other lease activated
    under_review --> not_selected: other lease activated
    rejected --> [*]
    converted --> [*]
    withdrawn --> [*]
    not_selected --> [*]
```

### ST-04 Viewing
```mermaid
stateDiagram-v2
    [*] --> requested
    requested --> scheduled: confirmed with escort
    [*] --> scheduled: staff books directly
    scheduled --> scheduled: rescheduled
    scheduled --> completed: held and feedback recorded
    scheduled --> cancelled
    requested --> cancelled
    scheduled --> no_show
    completed --> [*]
    cancelled --> [*]
    no_show --> [*]
```

### ST-05 Lease
```mermaid
stateDiagram-v2
    [*] --> draft
    draft --> pending_approval: submit
    pending_approval --> draft: returned
    pending_approval --> awaiting_signatures: manager approves and freeze
    awaiting_signatures --> draft: terms edited - version up
    awaiting_signatures --> active: both signed
    awaiting_signatures --> cancelled: declined or cancelled
    draft --> cancelled
    active --> expired: end date passed
    active --> terminated: approved early termination
    expired --> [*]
    terminated --> [*]
    cancelled --> [*]
```

### ST-06 Charge and signature
```mermaid
stateDiagram-v2
    state "Charge" as Charge {
        [*] --> due
        due --> partially_paid: part receipt
        partially_paid --> paid: balance received
        due --> paid: full receipt
        due --> void
        paid --> due: reversal
    }
```
Lease versions are immutable snapshots. Signature states are `pending → signed | declined`, and `pending/signed → voided` on a version change. Signatures reference `lease_version_id`, not a separate loose version number.

### ST-07 Maintenance
```mermaid
stateDiagram-v2
    [*] --> submitted
    submitted --> triaged
    submitted --> cancelled
    triaged --> assigned
    triaged --> cancelled
    assigned --> in_progress
    in_progress --> resolved
    resolved --> closed: reporter confirms
    resolved --> in_progress: reopened
    closed --> [*]
    cancelled --> [*]
```

### ST-08 Owner payout
```mermaid
stateDiagram-v2
    [*] --> calculated
    calculated --> approved: manager
    approved --> paid: transfer recorded
    calculated --> void: recalculated
    approved --> void
    paid --> [*]
```

**Transition enforcement:** each lifecycle service owns an allowed-transition map; invalid transitions throw a domain exception returned as 422. Unit test every legal and a sample of illegal transitions.
