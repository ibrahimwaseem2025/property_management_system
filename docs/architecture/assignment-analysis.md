# Assignment Analysis — `docs/assignment/Assignment_Descriptions.docx`

**Source:** `docs/assignment/Assignment_Descriptions.docx` (66,505 bytes)
**Title:** Assignment Guide · **Institution:** Villa College · **Author:** Hussain Naushad · **Date on cover:** 7 June 2026
**Method:** the DOCX was read directly (XML extraction). It has 126 paragraph blocks, 7 Heading-1 sections and one table. It has no embedded images, diagrams or media; the `word/media` folder and all image relationship entries are absent. The decorative shapes on the cover are not content.

---

## 1. Assignment purpose and context

The assignment asks a student team to design and build a property management system for Housing_4_Raajje, with three physical branches:

- Branch 1 — Malé
- Branch 2 — Hulhumalé
- Branch 3 — Villingili

The document describes the problem, the user roles, the core features, the system requirements, the required technical documents, an AI-use warning and the submission order.

---

## 2. User roles named in the assignment

| Role | Assignment summary |
|---|---|
| System Administrator | Manages users, roles, branches, system configuration and oversight of system-wide activity. |
| Branch Manager | Runs a branch: oversees staff, owners, clients and local operations. |
| Property Specialist / Staff | Verifies property submissions, handles matchmaking, viewings, lease execution and day-to-day property work. |
| Receptionist / Front Desk | First contact for owners and clients; captures inquiries, arranges appointments, updates basic profiles. |
| Property Owner | Registers property, lists and manages availability, views leases, earnings and viewing feedback, handles maintenance and messaging. |
| Client / Tenant | Searches properties, reviews lease terms, applies, manages viewings, payments, maintenance and messaging. |

**Gap:** "Guest" is not an assignment role. Public pages (landing, legal pages, public file shares, invitations) exist in the product but are outside the assignment's role list.

---

## 3. Core features listed in the assignment

### 3.1 Authentication and role-specific registration
- Login, logout, password reset.
- MFA (multi-factor authentication).
- Role-specific registration flows.
- Profile management.

### 3.2 Owner features
- Owner registration and verification.
- Property listing and availability control.
- Lease shortcut actions.
- Owner dashboard.
- Viewing feedback.
- Earnings view.

### 3.3 Client features
- Property search.
- Lease terms review.
- Communication hub with staff.

### 3.4 Staff and branch features
- Verification queue.
- Branch segmentation (Malé / Hulhumalé / Villingili).
- Branch matching.
- Viewings.
- Lease execution.
- Deposit handling.
- Payment method recording.
- Digital sign-off.
- Lease timeline.

### 3.5 Explicit functional requirements
- **FR-1:** the digital lease contract must log the executing staff ID, execution date and fixed lease duration.
- **FR-2:** the system must send automated SMS and email alerts for lease renewals, rent payments and maintenance requests.

### 3.6 Example table in the assignment
The document contains one example table with columns **Viewing Date / Staff Verification Status / Standardized Feedback Metric**. It illustrates a viewing log with standardised feedback, not a required database table.

---

## 4. Required technical documentation

The assignment lists six items, A–F:

| Item | Required content |
|---|---|
| **A. Conceptual diagram** | A high-level diagram of the system and its main entities or functions. |
| **B. Data dictionary** | Definitions of the data items/entities used by the system. |
| **C. Relational schema** | Tables, keys and relationships. |
| **D. Detailed use case tabulations** | At minimum: use case name, actors, objective, preconditions, trigger, normal flow, alternative flow, postconditions, business rules. |
| **E. Scrum meeting logs** | Record of sprint/Scrum meetings. |
| **F. Application screenshots** | Screenshots of the implemented application. |

### Other submission rules
- The prototype must be submitted and approved **before** development. Implementation screenshots must be at least 80% consistent with the approved prototype.
- The final report is submitted only after prototype approval.
- There is **no numeric marking rubric** in the document.
- Marks are deducted for excessive AI use. AI may be used only as limited supplementary help.
- The AI section contains an internal conflict: one callout says use AI to the "maximum" in a responsible way, while the warning says to limit AI use. The safe reading is **limited, supportive use with the student able to explain all work**.

---

## 5. Ambiguities found in the assignment

| Topic | What is undefined | Consequence for documents |
|---|---|---|
| "Conceptual diagram" notation | The document does not name a notation (UML, ER, context diagram or other). | This package uses a UML-style domain concept map with a standard context view and states its notation. |
| "Major functions" | The level of detail is not defined. | The conceptual diagram shows entities and major functions at domain level only. |
| Relational schema scope | Not stated whether all system tables or only core business tables are required. | Report C covers implemented business tables in full and lists the planned tables separately. |
| Data dictionary scope | Entity scope is not defined. | Report B covers implemented business entities plus platform-support tables that the assignment depends on (users, roles, branches). |
| Branch access control | Not stated whether a Branch Manager sees only their branch or all branches in the workspace. | Recorded as an open decision (UD-01). Current code is workspace-scoped only. |
| External providers | SMS, email, payment and e-signature providers are not specified. | No provider is chosen or claimed. |
| Chat supervision | Not stated whether staff monitor owner–client chat. | Chat is generic and off by default in the current implementation. |
| "80% consistent" with prototype | No measurement method is given. | Screenshot status is recorded factually; no consistency score is claimed. |

---

## 6. Comparison with the current repository

| Assignment area | Repository status | Evidence |
|---|---|---|
| Authentication, password reset, email verification, MFA | Implemented | `config/fortify.php`, `tests/Feature/Auth/` |
| Role-specific registration (owner/client); staff accounts by admin | Implemented | `createNewUser.php` validation `account_type` |
| Roles and permissions | Implemented for the kit and the current domains | `RoleAndPermissionSeeder` |
| Branch segmentation (office structure) | Implemented as branch records and service areas; no automatic branch-level data restriction in queries for staff | `app/Domains/Branches`, `docs/phases/phase_1/branches.md`, R2-D1/R3-D1 |
| Owner profiles, verification, sensitive-data protection | Implemented | Phase R1 code, `docs/phases/phase_02_profiles/` |
| Client profiles, preferences | Implemented | Phase R1 code |
| Property registration and verification queue (backend) | Implemented; the dedicated staff verification queue page is not | `app/Domains/Property`, `resources/js/Pages/Properties/Registrations/` |
| Property listings and availability | Backend service and tests only; no HTTP endpoints or pages | `app/Domains/Listings`, R3-D2 |
| Client search | Search scope exists on the listing model; no portal page/endpoint | `PropertyListing::scopeSearchable` |
| Role-specific dashboards (owner, client, staff, receptionist, branch manager) | Not implemented; only generic workspace/admin dashboards exist | `resources/js/composables/useSidebarItems.ts` |
| Inquiries, matching, applications | Not implemented at analysis time; shipped as R4 (`docs/phases/*/PHASE-LOG.md`) | approved design `docs/database_schema/SCHEMA-RECONCILIATION.md` §4.D |
| Viewings and feedback | Not implemented (planned R5) | Roadmap R5 |
| Leases, deposits, payments, sign-off, lease timeline | Not implemented (planned R6/R7) | Roadmap R6, R7 |
| Maintenance requests | Not implemented (planned R8) | Roadmap R8 |
| Automated SMS/email alerts for renewal, rent, maintenance (FR-2) | Not implemented; generic email/DB notifications exist | `app/Domains/Notifications`, `config/mail-templates.php` |
| Communication hub | Generic chat exists (off by default); no business-context (lease/application) conversations | `app/Domains/Chat`, `CHAT_ENABLED` |
| Earnings view | Not implemented (planned R7) | Roadmap R7 |
| Digital lease contract with staff ID/date/duration (FR-1) | Not implemented (planned R6) | Roadmap R6 §Leases |

---

## 7. Consequence for the documentation package

1. Report A–D is the mandatory core. This package delivers A–D and adds supporting domain and workflow models.
2. Reports E and F cannot be produced from code. Existing screenshots are indexed; Scrum logs are missing and must come from the team.
3. Every non-implemented assignment feature is marked Planned or Unclear. The documentation does not present planned entities as existing.
4. The assignment's functional requirements FR-1 and FR-2 are tracked to design items and marked Planned.
