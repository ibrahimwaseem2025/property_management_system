# Requirements Analysis

Sources: `Assignment_Descriptions.docx` (the only authority for *what* the system must do), `AUDIT-REPORT.md` and baseline docs (the authority for *what exists*).
Nothing here is invented; each FR cites its assignment requirement (AR-nn). Items the assignment does not specify are **assumptions (A-nn)** and carry a `UD-nn` in `business-rules.md`.

## 1. Actors

| Actor | Type | Source | Branch scope | Account model |
|---|---|---|---|---|
| System Administrator | Staff | Assignment §1A | All branches | Workspace `Admin` role `[TARGET]` mapping |
| Branch Manager | Staff | Assignment §1A | Branches where they are `branches.manager_id` | Workspace role `[TARGET]` |
| Staff / Property Specialist | Staff | Assignment §1A | Branches they are assigned to (`branch_user`), possibly several | Workspace role `[TARGET]` |
| Receptionist / Front Desk | Staff | Assignment §1A | Assigned branches | Workspace role `[TARGET]` |
| Property Owner | External | Assignment §1B | Own properties only | OwnerProfile linked to `users`; no global account type `[TARGET]` |
| Client (Tenant) | External | Assignment §1B | Own records only | ClientProfile linked to `users`; no global account type `[TARGET]` |
| System (scheduler/queue) | Internal | FR-2, matchmaker, lease timeline | n/a | No account |
| Email / SMS provider | External system | FR-2 | n/a | Integration |

Existing starter roles `Admin`, `Editor`, `User` (+ platform `is_super_admin`) `[EXISTING]`: mapping in `security/authorization.md` §2 (UD-02).

## 2. Assignment requirement list (AR-nn)

Extracted from the assignment so every later document can trace to it.

| ID | Requirement (paraphrased) | Assignment ref |
|---|---|---|
| AR-01 | Staff accounts are created only by admin provisioning | §2A |
| AR-02 | Separate login/registration workflows for owners, clients, staff | §2A |
| AR-03 | Owner profile: personal data, National ID/Passport, bank details, verified phone | §2A |
| AR-04 | Client profile: full name, sex, DOB, max rent, contact info | §2A |
| AR-05 | MFA mandatory for administrative roles, optional for externals | §2A |
| AR-06 | RBAC for the six roles | §1 |
| AR-07 | Digital apartment registration: type, room count, address (house/plot, goalhi, district/island), target rent | §2B |
| AR-08 | Auto-tag listing with owner's verified phone and match to nearest branch by district | §2B |
| AR-09 | Availability toggle: Available / Rented / Under Maintenance (maintenance hidden from search) | §2B |
| AR-10 | "Rented" shows shortcut to anonymised active lease ledger (start, duration, payment status) | §2B |
| AR-11 | Property dashboard: total view counter | §2B |
| AR-12 | Aggregated rejection reasons (charts), anonymised viewing timeline with staff notes | §2B |
| AR-13 | Earnings & payout dashboard: monthly yield minus platform fees, downloadable statements | §2B |
| AR-14 | Client search: rooms, max budget, location (Malé/Hulhumalé/Villingili) | §2C |
| AR-15 | Lease term selection: monthly to multi-year | §2C |
| AR-16 | Messaging between clients and owners under staff mediation | §2C |
| AR-17 | Staff verification queue for apartment registrations and client applications | §2D |
| AR-18 | Automatic grouping of staff, properties, clients by branch | §2D |
| AR-19 | Automated lease matchmaker on max-rent + location | §2D |
| AR-20 | Staff log viewings (client X viewed APT Y on date); capture qualitative comments | §2D |
| AR-21 | Owners see view count, dates, associated staff notes | §2D |
| AR-22 | Capture monthly rent, advance/security deposit, payment method at contract finalisation | §2D |
| AR-23 | Dual digital signatures (client + owner) | §2D |
| AR-24 | Lease timeline: rent start date, expiry from multi-year term | §2D |
| AR-25 | Clients submit rental applications | §1B |
| AR-26 | Clients track payments | §1B |
| AR-27 | Clients log maintenance requests; owners/staff interact on maintenance/contracts | §1B |
| AR-28 | FR-1: generate digital contract on match; log executing staff ID, date, duration | §3 |
| AR-29 | FR-2: automated SMS/Email alerts: renewals due, payments processed, new maintenance request | §3 |
| AR-30 | Branch Manager: branch staff performance, regional financial/occupancy reports, escalated disputes | §1A |
| AR-31 | System Admin: configuration, global parameters, master data, audit logs, DB backups | §1A |
| AR-32 | Receptionist: inquiries, schedule viewings, update basic contact profiles, route support tickets | §1A |
| AR-33 | Track which staff registered an apartment / managed a client relationship | Problem statement |
| AR-34 | Separate managerial actions and salary oversight from front-desk tasks | Problem statement |
| AR-35 | Technical documentation: conceptual diagram, data dictionary, relational schema, use-case tabulations, Scrum logs, screenshots | §4 |
| AR-36 | Prototype approved before development; final screenshots ≥80% consistent | §6 |
| AR-37 | AI use limited to supportive assistance | §5 |

## 3. Functional requirements (FR)

Priority: **M** must, **S** should, **C** could. Status: `[PHASE-1]` where delivered; `[EXISTING]` where the kit provides it; otherwise `[TARGET]`.

### 3.1 Accounts, access, organisation (Phase 2–3)
| ID | Requirement | AR | Pri | Status |
|---|---|---|---|---|
| FR-01 | Admin creates staff accounts; public registration cannot create staff | AR-01 | M | TARGET (kit has generic Fortify registration) |
| FR-02 | Owner and client self-registration on separate forms; each creates `users` + profile | AR-02,03,04 | M | TARGET |
| FR-03 | Email verification and login/ban enforcement | AR-02 | M | EXISTING |
| FR-04 | MFA enrolment available to all; enforced for Admin, Branch Manager, Specialist, Receptionist | AR-05 | M | PARTIAL (2FA exists; enforcement missing) |
| FR-05 | Define branches; assign staff (many-to-many) and a manager | AR-18 | M | PHASE-1 |
| FR-06 | Branch-scoped authorization for all branch-owned data | AR-06,18 | M | TARGET (Phase 1 gap) |
| FR-07 | District reference data mapping each district/island to one branch | AR-08 | M | TARGET |
| FR-08 | Owner profile with encrypted National ID/Passport and bank details; phone verification | AR-03 | M | TARGET |
| FR-09 | Client profile with sex, DOB, max rent, preferred districts, contact info | AR-04 | M | TARGET |
| FR-10 | Staff can update basic owner/client contact profiles (Receptionist: contact fields only) | AR-32 | S | TARGET |
| FR-11 | Admin audit-log viewer, settings, backups | AR-31 | M | EXISTING |

### 3.2 Properties (Phase 4)
| ID | Requirement | AR | Pri |
|---|---|---|---|
| FR-12 | Owner (or staff on owner's behalf) submits apartment registration with all assignment fields | AR-07 | M |
| FR-13 | System assigns branch from district and tags the owner's verified phone | AR-08 | M |
| FR-14 | Verification queue per branch; reviewer approves / rejects / requests changes with notes | AR-17 | M |
| FR-15 | Property images and ownership documents via the kit's file system | AR-07 | S |
| FR-16 | Owner toggles availability (Available / Under Maintenance); Rented is system-set from lease state (UD-05) | AR-09 | M |
| FR-17 | Record which staff created/verified/manages each property | AR-33 | M |

### 3.3 Discovery, applications, viewings (Phase 5–6)
| ID | Requirement | AR | Pri |
|---|---|---|---|
| FR-18 | Client search by rooms, max rent, district/branch area; only approved + available properties | AR-14 | M |
| FR-19 | Client submits a rental application with desired start date and term | AR-15,25 | M |
| FR-20 | Staff review applications; approve / reject; others on same property become not-selected after lease activation | AR-17 | M |
| FR-21 | Automated matchmaker suggests clients for a newly approved property (max rent + location) | AR-19 | S |
| FR-22 | Viewing requested (client/receptionist) → scheduled → completed / cancelled / no-show | AR-20,32 | M |
| FR-23 | On completion staff record standardised reason(s) + comment + owner-safe summary | AR-12,20 | M |
| FR-24 | Owner dashboard: total completed viewings, reason breakdown, anonymised timeline | AR-11,12,21 | M |

### 3.4 Leasing and finance (Phase 7–8)
| ID | Requirement | AR | Pri |
|---|---|---|---|
| FR-25 | Staff generate a lease from an approved application: executing staff ID, date, term, rent, deposit, advance, payment method | AR-22,28 | M |
| FR-26 | Lease approval by Branch Manager (UD-06) | AR-28 | M |
| FR-27 | Contract document generated from a frozen terms snapshot with content hash | AR-28 | M |
| FR-28 | Owner and client each sign digitally; lease activates when both have signed the current version | AR-23 | M |
| FR-29 | Lease timeline: start date, end date from term; renewal-due detection | AR-24 | M |
| FR-30 | Property becomes Rented on activation; owner sees anonymised ledger shortcut | AR-09,10 | M |
| FR-31 | Charges generated (deposit, advance, monthly rent); payments recorded append-only with receipts | AR-22,26 | M |
| FR-32 | Client sees own charges/payments; owner sees anonymised ledger | AR-10,26 | M |
| FR-33 | Owner earnings dashboard and downloadable monthly statements (rent − management fee) | AR-13 | M |
| FR-34 | Security deposit tracked separately; refund workflow | R-07 | S |

### 3.5 Maintenance, communication, notifications, reporting (Phase 9–10)
| ID | Requirement | AR | Pri |
|---|---|---|---|
| FR-35 | Client (active lease) or owner submits maintenance request with photos | AR-27 | M |
| FR-36 | Staff triage, assign, update, resolve; internal vs visible updates | AR-27 | M |
| FR-37 | Staff-mediated messaging between client and owner (UD-11) | AR-16 | S |
| FR-38 | Automated email/SMS for renewal due, payment processed, maintenance submitted | AR-29 | M |
| FR-39 | Receptionist inquiry log and routing | AR-32 | C |
| FR-40 | Branch Manager reports: occupancy, financial, staff performance, dispute escalation list | AR-30 | M |
| FR-41 | Admin master-data screens (districts, feedback reasons, settings) | AR-31 | S |

## 4. Non-functional requirements (NFR)

| ID | Category | Requirement | Verification |
|---|---|---|---|
| NFR-S01 | Security | Deny by default; every route-bound resource passes a policy | Feature tests per role (SR-04) |
| NFR-S02 | Security | National ID, passport and bank account numbers encrypted at rest and masked in UI | Unit + UI test |
| NFR-S03 | Security | Cross-branch and cross-owner object access returns 403/404 | Isolation tests every phase |
| NFR-S04 | Security | Staff and Admin require MFA | Test of middleware |
| NFR-S05 | Security | Authorization failures and sensitive reads logged | Activity-log assertions |
| NFR-D01 | Data integrity | Financial rows are never updated or deleted; corrections are reversing rows | DB-level + test |
| NFR-D02 | Data integrity | At most one live lease per property; one open application per client-property | Constraint + test |
| NFR-D03 | Data integrity | Denormalised `branch_id` equals the parent property's branch | Service + invariant test |
| NFR-P01 | Performance | Search and list pages paginated; indexed filter columns | Query review |
| NFR-A01 | Availability | Backups of DB and file storage (kit ops feature) | Restore drill documented |
| NFR-U01 | Usability | Consistent Command UI components; status badges on lifecycle entities; confirmations on irreversible actions | Prototype comparison |
| NFR-U02 | Usability | Responsive layout for client/owner portal | Manual test |
| NFR-M01 | Maintainability | New modules follow the kit's domain folder, module-registry, activity-log and broadcast conventions | Code review checklist |
| NFR-M02 | Maintainability | Pint, Larastan, Pest, Vitest, vue-tsc remain green | CI |
| NFR-L01 | Localisation | English minimum; Dhivehi not required by assignment (assumption A-06) | n/a |
| NFR-C01 | Compliance | Privacy-by-design and retention policy (UD-14) | Review |

## 5. Assumptions (explicit)

| ID | Assumption | Linked decision |
|---|---|---|
| A-01 | One organisation, three branches, one workspace | ADR-001 |
| A-02 | Currency is MVR | UD-13 |
| A-03 | No online payment gateway; payments recorded by staff from bank evidence | ADR-009 |
| A-04 | "Client Applications" in the verification queue means rental applications; client registrations are checked too | UD-04 |
| A-05 | Salary/payroll is out of scope | UD-08 |
| A-06 | English UI only | NFR-L01 |
| A-07 | ~20 staff, so scale demands are modest | NFR-P01 |
