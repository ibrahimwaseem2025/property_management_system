# Use Cases

Tabulations use the **exact fields required by assignment §4D**: use case name, actors involved, objective, preconditions, trigger, normal flow, alternative flow, postconditions, relevant business rules.

## 1. FUN-01 System use-case diagram

**Purpose:** show which actor does what. Mermaid has no native UML use-case notation, so this is a flowchart approximation; a PlantUML source (true UML notation) follows for the report.
**Status:** target. UC-02 is `[PHASE-1]`; UC-23 is `[EXISTING]` starter-kit audit/backup capability only and is not a property-domain implementation.

```mermaid
flowchart LR
    Admin([System Administrator])
    Mgr([Branch Manager])
    Spec([Property Specialist])
    Recep([Receptionist])
    Owner([Property Owner])
    Client([Client])
    Sys([System scheduler])

    subgraph Org["Organisation"]
        UC01(UC-01 Provision staff)
        UC02(UC-02 Manage branches)
        UC23(UC-23 Audit and backups)
        UC20(UC-20 Branch reports)
    end
    subgraph Parties["Registration"]
        UC03(UC-03 Register owner)
        UC04(UC-04 Register client)
    end
    subgraph Prop["Property"]
        UC05(UC-05 Submit property)
        UC06(UC-06 Verify property)
        UC07(UC-07 Set availability)
        UC12(UC-12 Property dashboard)
    end
    subgraph Rent["Rental funnel"]
        UC08(UC-08 Search properties)
        UC09(UC-09 Submit application)
        UC10(UC-10 Review application)
        UC11(UC-11 Schedule and log viewing)
        UC21(UC-21 Auto-match)
        UC22(UC-22 Manage inquiries)
    end
    subgraph Lease["Lease and money"]
        UC13(UC-13 Create and approve lease)
        UC14(UC-14 Sign lease)
        UC15(UC-15 Record payment)
        UC16(UC-16 Earnings and statements)
    end
    subgraph Svc["Service"]
        UC17(UC-17 Maintenance request)
        UC18(UC-18 Mediated messaging)
        UC19(UC-19 Notifications)
    end

    Admin --> UC01 & UC02 & UC23
    Mgr --> UC02 & UC20 & UC13 & UC06
    Spec --> UC06 & UC10 & UC11 & UC13 & UC15 & UC17 & UC21 & UC18
    Recep --> UC11 & UC22 & UC04
    Owner --> UC03 & UC05 & UC07 & UC12 & UC14 & UC16 & UC17 & UC18
    Client --> UC04 & UC08 & UC09 & UC14 & UC17 & UC18
    Sys --> UC19 & UC21
```

### PlantUML (true UML use-case notation)

```plantuml
@startuml
left to right direction
actor "System Administrator" as Admin
actor "Branch Manager" as Mgr
actor "Property Specialist" as Spec
actor "Receptionist" as Recep
actor "Property Owner" as Owner
actor "Client" as Client
actor "Scheduler" as Sys

rectangle "HOUSING_4_RAAJJE" {
  usecase "Provision staff" as UC01
  usecase "Manage branches" as UC02
  usecase "Register owner" as UC03
  usecase "Register client" as UC04
  usecase "Submit property" as UC05
  usecase "Verify property" as UC06
  usecase "Set availability" as UC07
  usecase "Search properties" as UC08
  usecase "Submit application" as UC09
  usecase "Review application" as UC10
  usecase "Schedule and log viewing" as UC11
  usecase "Property dashboard" as UC12
  usecase "Create and approve lease" as UC13
  usecase "Sign lease" as UC14
  usecase "Record payment" as UC15
  usecase "Earnings and statements" as UC16
  usecase "Maintenance request" as UC17
  usecase "Mediated messaging" as UC18
  usecase "Notifications" as UC19
  usecase "Branch reports" as UC20
  usecase "Auto-match" as UC21
  usecase "Manage inquiries" as UC22
  usecase "Audit and backups" as UC23
}
Admin --> UC01
Admin --> UC02
Admin --> UC23
Mgr --> UC20
Mgr --> UC13
Mgr --> UC06
Spec --> UC06
Spec --> UC10
Spec --> UC11
Spec --> UC13
Spec --> UC15
Spec --> UC17
Recep --> UC11
Recep --> UC22
Recep --> UC04
Owner --> UC03
Owner --> UC05
Owner --> UC07
Owner --> UC12
Owner --> UC14
Owner --> UC16
Client --> UC04
Client --> UC08
Client --> UC09
Client --> UC14
Client --> UC17
Sys --> UC19
Sys --> UC21
UC13 ..> UC14 : <<include>>
UC13 ..> UC15 : <<extend>>
UC09 ..> UC11 : <<extend>>
@enduml
```

**Explanation:** Owner and Client share UC-14/17/18 but with different permissions. Manager is shown on UC-06/13 because the manager can act wherever a specialist can *and* approves leases (UD-06).

---

## 2. Use-case tabulations

Format: one table per use case. "BR" = business rules in `business-rules.md`. Status of the use case: `[PHASE-1]`, `[EXISTING]` or `[TARGET]`.

### UC-01 Provision staff account `[TARGET]`
| Field | Content |
|---|---|
| Use case name | Provision staff account |
| Actors | System Administrator (primary); new staff member (receives invitation) |
| Objective | Create an internal account with a role and branch assignments |
| Preconditions | Admin logged in with MFA; branches exist |
| Trigger | Admin selects "Add staff" |
| Normal flow | 1 Admin enters name, email, role. 2 Selects one or more branches (and optionally manager role for a branch). 3 System creates or updates the user, workspace membership, team-scoped role and branch_user rows; no global account-type column is assumed. 4 Invitation email sent. 5 Staff sets password, enrols MFA at first login |
| Alternative flow | A1 Email exists → validation error. A2 Invitation expires → Admin resends. A3 Role requires a branch but none chosen → rejected |
| Postconditions | Staff can log in after MFA; activity log entry recorded |
| Business rules | BR-03, BR-06, BR-10, BR-13 |

### UC-02 Manage branches and staff assignment `[PHASE-1]`
| Field | Content |
|---|---|
| Use case name | Manage branches and staff assignment |
| Actors | Admin (all branches); Branch Manager (own branch, target) |
| Objective | Create/edit/archive branches, assign staff, set manager |
| Preconditions | Authorised user; branch module enabled |
| Trigger | Open Branches page |
| Normal flow | 1 List branches. 2 Create or edit. 3 Assign staff from workspace members. 4 Set manager (auto-attached as staff). 5 Archive when closed |
| Alternative flow | A1 Duplicate name → error. A2 Remove staff who is manager → refused. A3 Target-state: non-staff account selected → rejected |
| Postconditions | Branch data updated; broadcast + activity log |
| Business rules | BR-01..07 |

### UC-03 Register as property owner `[TARGET]`
| Field | Content |
|---|---|
| Use case name | Register as property owner |
| Actors | Property Owner (primary); Receptionist/Specialist (may assist) |
| Objective | Create owner account and profile with identity, bank, phone |
| Preconditions | No existing account with the email or ID |
| Trigger | Owner opens "Register as owner" |
| Normal flow | 1 Enter name, email, password. 2 Enter National ID/passport, phone, bank details. 3 System creates a `users` identity and `owner_profiles` (`pending`), sends email verification. 4 Owner verifies email and phone (OTP). 5 Staff verifies identity → profile `active` |
| Alternative flow | A1 Duplicate ID hash → rejected. A2 Phone not verified → cannot submit properties. A3 Staff registers on behalf (walk-in) |
| Postconditions | Owner can log into portal; branch recorded from registering context |
| Business rules | BR-10..16 |

### UC-04 Register as client `[TARGET]`
| Field | Content |
|---|---|
| Use case name | Register as client |
| Actors | Client; Receptionist (assisted) |
| Objective | Create client account and profile |
| Preconditions | None |
| Trigger | Client opens "Register as client" |
| Normal flow | 1 Enter account details. 2 Enter full name, sex, DOB, contact, max rent, preferred districts. 3 System creates a `users` identity and `client_profiles` (`pending`). 4 Email + phone verification. 5 Staff verification → `active` |
| Alternative flow | A1 Under-age DOB → rejected. A2 Receptionist enters contact-only update later (FR-10) |
| Postconditions | Client can search; matchable once active with verified phone + max rent |
| Business rules | BR-10..18 |

### UC-05 Submit apartment registration `[TARGET]`
| Field | Content |
|---|---|
| Use case name | Submit apartment registration |
| Actors | Owner (or staff on owner's behalf) |
| Objective | Digitise the paper registration form |
| Preconditions | Owner `active`, phone verified |
| Trigger | "Add property" |
| Normal flow | 1 Enter type, rooms, house/plot name, goalhi, district, rent, furnishing notes. 2 Upload photos/documents. 3 Submit. 4 System derives branch from district, generates reference, tags owner phone, status `submitted`, notifies branch queue |
| Alternative flow | A1 Save as draft. A2 District has no mapped branch → blocked, staff-assisted path. A3 Validation error |
| Postconditions | Property in branch verification queue |
| Business rules | BR-14, BR-20, BR-28 |

### UC-06 Verify property `[TARGET]`
| Field | Content |
|---|---|
| Use case name | Verify property |
| Actors | Property Specialist, Branch Manager (branch of property) |
| Objective | Compliance check before listing |
| Preconditions | Property `submitted`; reviewer in property's branch; reviewer ≠ data-entry author (UD-12) |
| Trigger | Reviewer opens queue item |
| Normal flow | 1 Take item (`under_review`). 2 Check documents/photos/rent. 3 Approve → `approved`, `listed_at` set, matchmaker triggered, owner notified |
| Alternative flow | A1 Request changes with notes → `changes_requested`, owner edits and resubmits. A2 Reject with notes |
| Postconditions | Review row logged; property listable if `available` |
| Business rules | BR-21..23, BR-28 |

### UC-07 Set property availability `[TARGET]`
| Field | Content |
|---|---|
| Use case name | Set property availability |
| Actors | Owner; Specialist (off-platform rentals) |
| Objective | Control search visibility |
| Preconditions | Property `approved` |
| Trigger | Toggle on property page |
| Normal flow | 1 Owner chooses Available or Under Maintenance. 2 System updates; hidden from search if maintenance |
| Alternative flow | A1 Owner tries Rented → explained: set automatically by lease (UD-05). A2 Live lease exists → toggle disabled; ledger shortcut shown |
| Postconditions | Status changed and logged |
| Business rules | BR-23, BR-24, BR-57 |

### UC-08 Search properties `[TARGET]`
| Field | Content |
|---|---|
| Use case name | Search properties |
| Actors | Client |
| Objective | Find matching listings |
| Preconditions | Client logged in; profile `active` |
| Trigger | Open Search |
| Normal flow | 1 Choose rooms, max rent, district. 2 System returns approved+available properties (paginated). 3 Client opens a result and may apply or request viewing |
| Alternative flow | A1 No result → suggest widening filters. A2 Exact address hidden until viewing scheduled (UD-16) |
| Postconditions | None (read-only) |
| Business rules | BR-15, BR-23, BR-30, BR-31 |

### UC-09 Submit rental application `[TARGET]`
| Field | Content |
|---|---|
| Use case name | Submit rental application |
| Actors | Client (or staff on behalf) |
| Objective | Express intent to rent a property |
| Preconditions | Client `active`; property listable; open-application cap not reached |
| Trigger | "Apply" |
| Normal flow | 1 Enter desired start and term. 2 Submit. 3 System creates `submitted` application in the property's branch queue and notifies staff |
| Alternative flow | A1 Duplicate open application → blocked. A2 Withdraw before lease signing |
| Postconditions | Application visible to branch staff |
| Business rules | BR-32..36 |

### UC-10 Review rental application `[TARGET]`
| Field | Content |
|---|---|
| Use case name | Review rental application |
| Actors | Specialist, Manager |
| Objective | Decide on application |
| Preconditions | Application `submitted`; reviewer in property's branch |
| Trigger | Open queue item |
| Normal flow | 1 Review client/viewing history (without sex/DOB-based criteria). 2 Approve → client notified; "Create lease" enabled |
| Alternative flow | A1 Reject with reason. A2 Request more info via mediated message |
| Postconditions | Status and reviewer recorded |
| Business rules | BR-15, BR-34, BR-35 |

### UC-11 Schedule and log viewing with feedback `[TARGET]`
| Field | Content |
|---|---|
| Use case name | Schedule and log viewing with feedback |
| Actors | Receptionist, Specialist (escort); Client (request) |
| Objective | Manage the viewing funnel and capture feedback |
| Preconditions | Property approved+available; client active |
| Trigger | Client request or receptionist booking |
| Normal flow | 1 Create/confirm viewing with date and escort. 2 Escort attends. 3 Marks completed; records standard reason(s), interest, client comment, owner summary. 4 System increments owner's view count |
| Alternative flow | A1 Reschedule/cancel with reason. A2 No-show → not counted. A3 Completion without feedback → blocked |
| Postconditions | Viewing `completed`; feedback stored; owner stats updated |
| Business rules | BR-40..46 |

### UC-12 View property dashboard `[TARGET]`
| Field | Content |
|---|---|
| Use case name | View property dashboard |
| Actors | Owner |
| Objective | See interest and reasons for non-selection |
| Preconditions | Owner owns the property |
| Trigger | Open property |
| Normal flow | 1 System shows total views, reason breakdown (e.g. "70% Little expensive"), anonymised timeline (date + owner summary). 2 If rented, show ledger shortcut |
| Alternative flow | A1 Fewer than N responses → charts hidden, counts only |
| Postconditions | None |
| Business rules | BR-43, BR-45, BR-46 |

### UC-13 Create and approve lease `[TARGET]`
| Field | Content |
|---|---|
| Use case name | Create and approve lease |
| Actors | Specialist (creates); Branch Manager (approves) |
| Objective | Produce contract, record executing staff, term, money terms |
| Preconditions | Application `approved`; property available; parties active |
| Trigger | "Create lease" on approved application |
| Normal flow | 1 Enter start date, term, rent, deposit, advance, payment method. 2 System computes end date, snapshot fee rate. 3 Submit for approval. 4 Manager approves → system freezes terms, generates PDF + hash, status `awaiting_signatures`, notifies parties |
| Alternative flow | A1 Manager returns for changes → `draft`. A2 Terms edited after freeze → version bump, signatures voided. A3 Another live lease on property → blocked |
| Postconditions | Lease with executing staff id and date recorded |
| Business rules | BR-50..55 |

### UC-14 Sign lease digitally `[TARGET]`
| Field | Content |
|---|---|
| Use case name | Sign lease digitally |
| Actors | Owner, Client |
| Objective | Execute the lease with dual signature |
| Preconditions | Lease `awaiting_signatures`; signer is that party; logged in |
| Trigger | Notification link |
| Normal flow | 1 Read contract and consent text. 2 Confirm identity (re-auth/MFA step). 3 Type or draw signature. 4 System stores hash, time, IP, user agent. 5 When both signed for current version → `active`, property `rented`, charges generated |
| Alternative flow | A1 Decline with reason → manager alerted. A2 Terms changed → previous signature voided |
| Postconditions | Immutable signature rows; lease active |
| Business rules | BR-55..57, ADR-010 |

### UC-15 Record payment or deposit `[TARGET]`
| Field | Content |
|---|---|
| Use case name | Record payment or deposit |
| Actors | Specialist, Branch Manager |
| Objective | Register money received/refunded |
| Preconditions | Charge exists and is not paid/void |
| Trigger | Staff receives bank slip/transfer |
| Normal flow | 1 Select charge. 2 Enter amount, method, reference, date; attach proof. 3 System creates `receipt` with receipt number, updates derived status, notifies client and owner |
| Alternative flow | A1 Amount > outstanding → rejected. A2 Error → reversal row + new receipt. A3 Refund of deposit needs manager approval |
| Postconditions | Append-only record |
| Business rules | BR-70..77 |

### UC-16 View earnings and statements `[TARGET]`
| Field | Content |
|---|---|
| Use case name | View earnings and download statement |
| Actors | Owner |
| Objective | See monthly yield minus fees |
| Preconditions | Owner has leases with payouts |
| Trigger | Open Earnings |
| Normal flow | 1 Choose period. 2 See gross, fee, net per property. 3 Download statement PDF |
| Alternative flow | A1 No payouts → empty state |
| Postconditions | Statement download logged |
| Business rules | BR-75, BR-77 |

### UC-17 Submit and process maintenance request `[TARGET]`
| Field | Content |
|---|---|
| Use case name | Submit and process maintenance request |
| Actors | Client or Owner (submit); Specialist (process) |
| Objective | Track a repair from report to closure |
| Preconditions | Client has active lease on property, or owner owns it |
| Trigger | "Report issue" |
| Normal flow | 1 Enter category, priority, description, photos. 2 Notify branch staff + owner. 3 Specialist triages/assigns. 4 Updates posted (public/internal). 5 Resolved → reporter confirms → closed |
| Alternative flow | A1 Reject/cancel with reason. A2 Reopen |
| Postconditions | Timeline preserved |
| Business rules | BR-80..83, BR-85 |

### UC-18 Staff-mediated messaging `[TARGET]`
| Field | Content |
|---|---|
| Use case name | Staff-mediated messaging |
| Actors | Client, Owner, Specialist |
| Objective | Coordinate viewings, furnishing, contract questions |
| Preconditions | A context exists (property/application/lease) |
| Trigger | "Message" on a context |
| Normal flow | 1 System creates/opens a `mediated` conversation with the assigned staff included. 2 Parties post; staff can read all |
| Alternative flow | A1 Direct owner↔client DM attempt → not available |
| Postconditions | Messages retained |
| Business rules | BR-84 |

### UC-19 Receive automated notifications `[TARGET]`
| Field | Content |
|---|---|
| Use case name | Receive automated notifications |
| Actors | System (primary); Client, Owner, staff (recipients) |
| Objective | FR-2 alerts |
| Preconditions | Event occurs; recipient has channel |
| Trigger | Lease nearing end; payment recorded; maintenance submitted |
| Normal flow | 1 Event/scheduler dispatches notification. 2 Queue sends in-app + email (+ SMS when enabled) |
| Alternative flow | A1 Provider failure → retry then log. A2 Reminder already sent → skipped |
| Postconditions | Delivery recorded |
| Business rules | BR-85 |

### UC-20 Generate branch reports `[TARGET]`
| Field | Content |
|---|---|
| Use case name | Generate branch reports |
| Actors | Branch Manager (own branches); Admin (all) |
| Objective | Occupancy, financial, staff performance |
| Preconditions | Manager of branch |
| Trigger | Open Reports |
| Normal flow | 1 Select branch and period. 2 View occupancy, receipts/fees, counts per staff (properties registered, viewings, leases executed). 3 Export |
| Alternative flow | A1 Other branch requested → denied |
| Postconditions | None |
| Business rules | BR-28, BR-87 |

### UC-21 Run automated lease matchmaker `[TARGET]`
| Field | Content |
|---|---|
| Use case name | Run automated lease matchmaker |
| Actors | System; Specialist (acts on results) |
| Objective | Suggest clients for new listings |
| Preconditions | Property approved+available; clients matchable |
| Trigger | Property approval, or client criteria change |
| Normal flow | 1 Select clients with max_rent ≥ rent and district in preferences (or none stated). 2 Store as `suggested`. 3 Specialist contacts, dismisses, or starts an application |
| Alternative flow | A1 No match → nothing stored |
| Postconditions | `property_matches` rows |
| Business rules | BR-15, BR-17 |

### UC-22 Manage inquiries `[TARGET]` (Could)
| Field | Content |
|---|---|
| Use case name | Manage inquiries |
| Actors | Receptionist |
| Objective | Log and route initial inquiries/support tickets |
| Preconditions | Receptionist of branch |
| Trigger | Call/walk-in/web inquiry |
| Normal flow | 1 Log inquiry. 2 Route to specialist. 3 Specialist resolves |
| Alternative flow | A1 Convert to client registration |
| Postconditions | Inquiry status tracked |
| Business rules | Branch scoping |

### UC-23 Audit logs, settings and backups `[EXISTING]`
| Field | Content |
|---|---|
| Use case name | Audit logs, settings and backups |
| Actors | System Administrator |
| Objective | Governance and recovery |
| Preconditions | Admin with MFA |
| Trigger | Open admin/ops pages |
| Normal flow | Review activity log, adjust settings/master data (districts, reasons), run/verify backups |
| Alternative flow | Backup failure → alert |
| Postconditions | Operations recorded |
| Business rules | BR-86 |
