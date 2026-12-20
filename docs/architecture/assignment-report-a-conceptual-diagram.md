# Assignment Report A — Conceptual Diagram

**Deliverable:** A. Conceptual Diagram
**System:** HOUSING_4_RAAJJE property management system
**Date:** 2026-12-16
**Status of the diagram:** mixed — implemented core (solid), planned extensions (dashed).

---

## 1. Purpose

Give a single high-level view of the system: the actors who use it, the main business entities, the major functions, and how the implemented core relates to the planned parts of the assignment scope.

## 2. Notation and scope

- **Notation:** UML 2.5–style conceptual/domain diagram rendered with Mermaid. Boxes are business concepts (not code classes); dashed boxes and dashed lines are planned concepts (approved design: `docs/database_schema/SCHEMA-RECONCILIATION.md` §4) and had no code at diagram time; the R1–R9 phases have since implemented them (`docs/phases/*/PHASE-LOG.md`).
- **Rationale:** the assignment does not prescribe a notation. A domain concept map answers "what does the business system contain?" better than a class diagram at this level.
- **Scope:** the Housing_4_Raajje workspace, its staff and external users, and the platform administrator. Technical infrastructure (Redis, queues) is excluded from the concept view; it is shown in `02-conceptual-and-domain-model.md` §1.
- **Source authority:** migrations and code in the repository; planned items from the approved roadmap only.

## 3. Actors

| Actor | Type | Relation to system |
|---|---|---|
| System Administrator | Human, internal | Operates platform accounts, roles, workspaces, settings. |
| Branch Manager | Human, internal | Runs a branch and its property/profile work. |
| Property Specialist / Staff | Human, internal | Reviews property registrations, manages properties and clients. |
| Receptionist / Front Desk | Human, internal | Captures first contact and maintains client contact records. |
| Property Owner | Human, external | Registers property and (planned) monitors leases, earnings, feedback. |
| Client / Tenant | Human, external | Maintains rental profile and (planned) searches, applies, pays, reports maintenance. |
| Public visitor | Human, external, not an assignment role | Uses public landing, legal pages, share links and invitations. |

## 4. The conceptual diagram

```mermaid
flowchart TB
    subgraph Actors["Actors"]
        A1[System Administrator]
        A2[Branch Manager]
        A3[Property Specialist / Staff]
        A4[Receptionist]
        A5[Property Owner]
        A6[Client / Tenant]
    end

    subgraph Core["Implemented business core"]
        C1([Identity and Access<br/>account, role, workspace, MFA])
        C2([Organisation<br/>branch, island, local area, service coverage])
        C3([People Profiles<br/>owner profile, client profile,<br/>encrypted identity, preferences])
        C4([Property Registration<br/>draft to approved or rejected])
        C5([Property Asset<br/>property, unit, ownership history,<br/>management agreement, media])
        C6([Listing<br/>publication status, availability status,<br/>rent and lease bounds])
    end

    subgraph Planned["Planned business extensions - no code yet"]
        P1([Inquiry and Matching<br/>client inquiry, match run,<br/>property match, application])
        P2([Viewing and Feedback<br/>schedule, complete, standardised reasons])
        P3([Lease and Signature<br/>parties, contract version, dual sign-off])
        P4([Finance<br/>rent schedule, payment, allocation, deposit,<br/>management fee, owner payout])
        P5([Maintenance and Mediated Chat<br/>request, updates, cost, delivery log])
    end

    A1 --> C1
    A2 --> C1
    A3 --> C1
    A4 --> C1
    A5 --> C1
    A6 --> C1

    A4 --> C3
    A5 --> C3
    A6 --> C3
    A5 --> C4
    A3 --> C4
    A2 --> C4
    C4 -->|approved becomes| C5
    C5 --> C6
    C2 -->|serves location of| C5
    C3 -->|owns via ownership history| C5

    C6 -.-> P1
    P1 -.-> P2
    P1 -.-> P3
    P3 -.-> P4
    P2 -.-> P3
    C5 -.-> P5
    P3 -.-> P5

    A6 -.-> P1
    A6 -.-> P2
    A6 -.-> P3
    A6 -.-> P4
    A6 -.-> P5
    A2 -.-> P3
    A2 -.-> P4
    A3 -.-> P1
    A3 -.-> P2
    A5 -.-> P5
```

**Legend:** solid line = implemented interaction or relationship; dashed line = planned.

## 5. Concept definitions

| Concept | Meaning | Status | Evidence |
|---|---|---|---|
| Identity and Access | User account, workspace membership, role and permission, optional TOTP MFA with mandatory policy for administrators. | Implemented | `users`, `workspaces`, `roles`, `permissions`, `config/fortify.php` |
| Organisation | Physical branch offices Malé, Hulhumalé and Villingili; island coverage that maps a property location to a serving branch. | Implemented | `branches`, `branch_service_areas`, `BranchResolver` |
| People Profiles | Workspace-scoped owner and client records. Identity documents are encrypted in a shared registry. Clients keep structured rental preferences. | Implemented | `owner_profiles`, `client_profiles`, `identity_registry`, `client_preferences` |
| Property Registration | Owner's submission that is reviewed by staff and converted to a property on approval. | Implemented | `property_registrations`, `PropertyLifecycle` |
| Property Asset | Approved physical property with rentable units, dated ownership history, management agreement with fee terms, and gallery media. | Implemented | `properties`, `property_units`, `property_ownerships`, `property_management_agreements`, `property_media` |
| Listing | Offer of one unit to the market with publication and availability axes and rent/lease bounds. | Partially implemented (backend only) | `property_listings`, `ListingLifecycle` |
| Inquiry and Matching | First-contact inquiries, match runs from client preferences, rental applications. | Planned (R4); shipped (`docs/phases/*/PHASE-LOG.md`) | approved design `docs/database_schema/SCHEMA-RECONCILIATION.md` §4.D |
| Viewing and Feedback | Viewing scheduling, completion by staff, standardised feedback reasons and owner-safe summary. | Planned (R5) | Roadmap R5 |
| Lease and Signature | Lease contract with executing staff, dates, duration, versioned documents and owner/client signatures. | Planned (R6) | Roadmap R6 |
| Finance | Rent schedules, append-only payments, allocations, deposits, management fees and owner payouts. | Planned (R7) | Roadmap R7 |
| Maintenance and Mediated Chat | Maintenance requests with visibility-flagged updates and costs; business-context conversations; delivery log for alerts. | Planned (R8) | Roadmap R8 |

## 6. Alignment with assignment core features

| Assignment feature | Shown in diagram | Status |
|---|---|---|
| Authentication, MFA, role-specific registration | Identity and Access | Implemented |
| Profile management | People Profiles | Implemented |
| Owner registration/verification, property submission | People Profiles → Property Registration | Implemented |
| Staff verification queue | Property Registration | Implemented |
| Branch segmentation and branch matching | Organisation → Property Asset | Implemented as data and branch derivation; no branch-level visibility restriction |
| Property listing / availability | Listing | Partially implemented |
| Client search / lease terms | Listing + planned Inquiry/Matching and Lease | Planned |
| Viewing feedback | planned Viewing and Feedback | Planned |
| Lease execution, deposit, payment, digital sign-off, timeline | planned Lease and Finance | Planned |
| Maintenance and messaging | planned Maintenance and Mediated Chat | Planned |
| SMS/email alerts (FR-2) | Not a separate box; part of planned delivery log | Planned |
| Earnings | planned Finance | Planned |

## 7. Limitations

1. The diagram mixes current and planned concepts. Dashed elements come only from the approved roadmap and are not implemented.
2. It does not show the starter-kit modules (files, chat, notifications, admin monitoring) except where they support the business concepts.
3. It does not show entity attributes or cardinalities; see `02-conceptual-and-domain-model.md` §3 and Report C.
4. No claim is made about the assignment prototype or its 80% screenshot consistency rule.
