# Supplement S2 — UML Use‑Case Diagram (with system boundary) & Activity Diagrams

**Status:** New supplement. Complements (does not replace) `03-role-model.md`, whose
§2/§5 "use‑case overviews" are flowcharts without a system boundary, and
`assignment-report-d-use-cases.md` (the tabulated UC‑01…UC‑14, which this file indexes
but does not repeat).
**Notation:** Diagrams 1–2 follow UML use‑case conventions (actors outside the system
boundary, `«include»`/`«extend»`). **Mermaid limitation:** Mermaid has no native
use‑case‑diagram type, so ovals are rendered as rounded nodes inside a boundary
subgraph; dashed labelled connectors carry `«include»`/`«extend»`. The underlying
model is notation‑correct and transfers 1:1 to PlantUML/diagrams.net for submission.
Activity diagrams use swimlanes (lane = responsible actor) — Mermaid renders lanes as
subgraphs; decisions are diamonds, merges are explicit join nodes.

## 1. Use‑case diagram — Implemented functions only

```mermaid
flowchart LR
    SA([System Administrator])
    BM([Branch Manager])
    ST([Property Specialist])
    RC([Receptionist])
    OW([Owner])
    CL([Client])
    GU([Guest])

    subgraph SYS["HOUSING_4_RAAJJE — system boundary"]
        UC2((UC2 Register as Owner/Client))
        UC1((UC1 Authenticate + manage own profile))
        UC1a((Confirm TOTP<br/>when admin policy on))
        UC3((UC3 Manage branches<br/>+ service areas))
        UC4((UC4 Manage owner/client<br/>profiles + verify))
        UC5((UC5 Submit property<br/>registration))
        UC6((UC6 Review registration<br/>approve/reject))
        UC7((UC7 Manage properties, units,<br/>ownerships, agreements, media))
        UC8((UC8 Administer users, roles,<br/>workspaces, modules))
        UC9((UC9 Configure settings,<br/>mail, storage, backups))
        UCvisit((Browse public pages<br/>landing/legal/share))
    end

    GU --> UCvisit
    GU --> UC2
    OW --> UC2
    CL --> UC2
    SA --> UC1
    BM --> UC1
    ST --> UC1
    RC --> UC1
    OW --> UC1
    CL --> UC1
    UC1 -. «include» .-> UC1a
    SA --> UC3
    BM --> UC3
    SA --> UC4
    BM --> UC4
    ST --> UC4
    RC --> UC4
    OW --> UC5
    ST --> UC6
    BM --> UC6
    UC6 -. «include» .-> UC7
    ST --> UC7
    BM --> UC7
    SA --> UC8
    SA --> UC9
```

**Status:** Implemented. Numbering matches Report D (`assignment-report-d…md` UC‑01…UC‑07,
UC‑14). UC10/UC11 (listings) are **excluded here** because no actor can invoke them
(no HTTP/UI — `03-…:80`); drawing them in a use‑case diagram would claim a reachable
function that does not exist. They appear in §2 as backend‑only steps.

**Evidence:** `03-…:90-108` permission matrix; `CreateNewUser` (`account_type` gate,
`03-…:226`); `EnsureTwoFactorConfirmed` (`03-…:228`); `routes/workspace.php` branch/
owner/client/property routes (`:218-281` ff.).

## 2. Use‑case diagram — Planned functions (R4–R8, no code)

```mermaid
flowchart LR
    RC2([Receptionist])
    ST2([Property Specialist])
    BM2([Branch Manager])
    OW2([Owner])
    CL2([Client])

    subgraph SYS2["HOUSING_4_RAAJJE — planned extension (R4-R8)"]
        U1((UC8 Capture inquiry<br/>+ run matching))
        U2((UC10 Submit rental<br/>application))
        U3((UC9 Schedule + complete<br/>viewing, record feedback))
        U4((UC11 Prepare lease,<br/>dual sign-off, activate))
        U5((UC12 Record payment,<br/>allocate, payout))
        U6((UC13 Report + resolve<br/>maintenance, alerts))
        U7((Mediated business chat<br/>UC13 extension))
    end

    RC2 --> U1
    ST2 --> U1
    CL2 --> U2
    RC2 --> U3
    ST2 --> U3
    CL2 --> U2
    ST2 --> U4
    BM2 --> U4
    OW2 --> U4
    CL2 --> U4
    U4 -. «include» .-> U5
    ST2 --> U5
    BM2 --> U5
    OW2 --> U6
    CL2 --> U6
    ST2 --> U6
    CL2 --> U7
    OW2 --> U7
    ST2 --> U7
    U6 -. «extend» .-> U7
```

**Status:** **Planned (R4–R8)** — every node. `«extend»`: mediated chat extends the
maintenance conversation context (shipped R8 — `docs/phases/phase_08_maintenance/PHASE-LOG.md`);
it is not a standalone client feature yet. FR‑1 sits inside UC11, FR‑2 inside UC12/UC13
alerts. **Evidence:** roadmap `:102-170`; Report D UC‑08…UC‑13.

## 3. Activity diagram — Owner property registration → approval → listing (Implemented + 1 backend step)

Business view of the flow sequenced technically in `05-…` §2. Swimlane = actor.

```mermaid
flowchart TB
    subgraph L1["Owner"]
        A1([Start]) --> A2[Draft registration<br/>island, type, rooms, rent]
        A2 --> A3{Profile active +<br/>phone verified? BR-14}
        A3 -->|no| A2
        A3 -->|yes| A4[Submit registration]
        A13[Resubmit after<br/>changes requested] --> A3
    end
    subgraph L2["Staff / Branch Manager"]
        A5[Take under review]
        A6{Decision}
        A7[Reject with reason]
        A8[Request changes]
        A9[Approve]
    end
    subgraph L3["System"]
        A10[BranchResolver: derive<br/>serving branch from<br/>service-area coverage BR-20]
        A11[ReferenceAllocator:<br/>property code]
        A12[Create property + unit A-1<br/>+ ownership, atomically]
        A14[ListingLifecycle.publish<br/>BACKEND ONLY — no page]
    end
    A4 --> A10 --> A5 --> A6
    A6 -->|reject| A7 --> END1([End: rejected])
    A6 -->|changes| A8 --> A13
    A6 -->|approve| A9 --> A11 --> A12 --> A14 --> END2([End: approved<br/>+ publishable listing])
```

**Status:** Implemented end‑to‑approved‑property; the final publish step is
**Partially implemented** (service/tests only). **Evidence:** `05-…:88-93`;
`PropertyLifecycle`, `BranchResolver`, `ReferenceAllocator` (`04-…:93`).

## 4. Activity diagram — Acquisition → viewing → application (Planned R4/R5)

```mermaid
flowchart TB
    subgraph M1["Client / Receptionist"]
        B1([Inquiry received<br/>portal or walk-in]) --> B2[Record inquiry +<br/>branch + assignee]
        B2 --> B3[MatchmakerService:<br/>preferences-only run BR-15]
        B9([Viewing scheduled]) --> B10[Attend viewing<br/>with staff escort]
        B12[Submit rental application<br/>offered rent]
    end
    subgraph M2["Staff / Specialist"]
        B4{Match found?}
        B5[Contact client about<br/>suggested matches]
        B6[Schedule viewing<br/>future time, escort assigned]
        B7[Complete viewing:<br/>staff id + completed_at]
        B8[Record standardised feedback<br/>reasons + owner_summary]
        B11{Review application}
        B13[Approve -> listing reserved<br/>BR-33 one-open cap]
        B14[Reject / request info]
    end
    subgraph M3["Owner (read-only)"]
        B15[See counts + reason %<br/>anonymised timeline only]
    end
    B3 --> B4
    B4 -->|no| B1
    B4 -->|yes| B5 --> B6 --> B9 --> B10 --> B7 --> B8 --> B15
    B8 --> B12 --> B11
    B11 -->|approve| B13 --> END([Ready for lease R6])
    B11 -->|reject| B14 --> END
```

**Status:** **Planned.** **Evidence:** roadmap R4 (`:106-112`) and R5 (`:120-126`);
BR‑15 (matching never reads sex/DOB), BR‑33 partial‑unique open‑application cap.
The owner lane is deliberately read‑only aggregates — raw client comments never
appear there (payload‑key tests, roadmap `:126`).

## 5. Activity diagram — Lease execution → first payment (Planned R6/R7/R8)

```mermaid
flowchart TB
    subgraph N1["Staff / Branch Manager"]
        C1[Prepare lease draft<br/>terms, duration, rent] --> C2{Approve lease?<br/>BR-52 approved_by/at}
        C2 -->|no| C1
        C2 -->|yes| C3[Generate contract v_n<br/>SHA-256 hash + terms snapshot]
        C8[Activate lease<br/>ONE transaction] --> C9[Deposit + advance/first<br/>rent schedules created]
        C13[Record payment<br/>append-only receipt]
        C14[Allocate to schedule<br/>caps both sides]
        C15[Fee from active agreement<br/>+ payout calculation]
    end
    subgraph N2["Owner + Client"]
        C4[Sign final version<br/>typed/drawn, hash checked]
        C5{Version bumped?}
        C6[Both signatures<br/>fully_signed_at]
    end
    subgraph N3["System / Scheduler"]
        C7[Void pending signatures<br/>on version bump]
        C10[Listing -> rented<br/>one live lease/unit BR-54]
        C11[Renewal reminders<br/>dedupe renewal_reminder_sent_at]
        C12[FR-2 alerts: email/SMS<br/>delivery logged]
    end
    C3 --> C4 --> C5
    C5 -->|yes| C7 --> C3
    C5 -->|no| C6 --> C8 --> C9 --> C10
    C9 --> C13 --> C14 --> C15 --> END([Lease live; owner payout<br/>calculated -> approved -> paid])
    C8 -.-> C11
    C13 -.-> C12
    C15 -.-> C12
```

**Status:** **Planned.** **Evidence:** roadmap R6 (`:134-140`), R7 (`:148-154`), R8
delivery logging (`:162`). FR‑1 fields (executing staff id, execution date, fixed
duration) are written at draft/activation; FR‑2 alerts are dashed because no SMS
channel exists yet. The version‑bump loop is the single most examinable decision in
the planned design — a signed contract can never silently change.

**Limitations:** Mermaid swimlanes are subgraphs (no fork/join bars, no object flow);
concurrency is shown only where the roadmap evidences it (signature race → single
activation, roadmap `:140`).
