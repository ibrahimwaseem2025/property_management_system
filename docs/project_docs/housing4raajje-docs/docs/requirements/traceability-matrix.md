# Requirements Traceability Matrix

Maps each assignment requirement (AR) to the functional requirements, design artefacts, phase, and the evidence you will need at submission. Status = implementation status today.

| AR | FR | Design (tables / modules) | Diagrams / docs | Phase | Evidence for submission | Status |
|---|---|---|---|---|---|---|
| AR-01 | FR-01 | Staff provisioning service; workspace membership; team-scoped role | UC-01, WF-11, SEC-03 | 2 | Screenshot SS-03; feature test | TARGET |
| AR-02 | FR-02, FR-03 | Owner/client registration, portal routes | UC-03/04, WF-01/02 | 3 | SS-04; tests | PARTIAL |
| AR-03 | FR-08 | `owner_profiles` (encrypted fields) | DB-02a, UC-03 | 3 | Data dictionary; masking test | TARGET |
| AR-04 | FR-09 | `client_profiles`, preferred districts | DB-02a, UC-04 | 3 | Data dictionary | TARGET |
| AR-05 | FR-04 | MFA middleware, Fortify 2FA | SEC-03, AU-03/04 | 2 | SS-01; middleware test | PARTIAL |
| AR-06 | FR-06 | Roles, `BranchAccess`, policies | SEC-01/02, ADR-004/005 | 2 | Matrix test results | TARGET |
| AR-07 | FR-12, FR-15 | `properties`, files | DB-02b, UC-05, WF-03 | 4 | SS-05 | TARGET |
| AR-08 | FR-13, FR-07 | `districts`, branch derivation | SYS-06, SEQ-01 | 2, 4 | Test of auto-match; seed list | TARGET |
| AR-09 | FR-16, FR-30 | availability status, lease activation | ST-02, UC-07 | 4, 7 | State test | TARGET |
| AR-10 | FR-30, FR-32 | anonymised ledger endpoint | SEQ-05, ADR-011 | 7–8 | SS-14; payload test | TARGET |
| AR-11 | FR-24 | completed viewings count | UC-12, SEQ-05 | 6 | SS-10 | TARGET |
| AR-12 | FR-23, FR-24 | `viewing_feedback`, reasons, owner summary | DB-02b, WF-06 | 6 | SS-10; anonymity test | TARGET |
| AR-13 | FR-33 | `owner_payouts`, statement PDF | WF-08, UC-16, ST-08 | 8 | SS-14; arithmetic test | TARGET |
| AR-14 | FR-18 | `PropertySearch` | WF-04, UC-08 | 5 | SS-07 | TARGET |
| AR-15 | FR-19, FR-25, FR-29 | `requested_term_months`, `leases.term_months` | DB-02c | 5, 7 | Date tests | TARGET |
| AR-16 | FR-37 | conversation extension | ADR-012, UC-18 | 9 | Chat tests | TARGET (kit chat exists) |
| AR-17 | FR-14, FR-20 | verification queue, application queue | WF-03/05 | 4, 5 | SS-06/08 | TARGET |
| AR-18 | FR-05, FR-06 | `branches`, `branch_user`, `branch_id` columns | SYS-06, DB-02 | 1, 2 | SS-02; isolation tests | PHASE-1 + gap |
| AR-19 | FR-21 | `property_matches`, `MatchmakerService` | WF-04, UC-21 | 5 | Matcher tests; BR-15 test | TARGET |
| AR-20 | FR-22, FR-23 | `viewings` | WF-06, ST-04, SEQ-02 | 6 | SS-09 | TARGET |
| AR-21 | FR-24 | owner insights | SEQ-05 | 6 | SS-10 | TARGET |
| AR-22 | FR-25, FR-31 | lease money fields, charges, payments | DB-02c, WF-08 | 7, 8 | SS-11/13 | TARGET |
| AR-23 | FR-28 | `lease_signatures`, `SignatureService` | SEQ-03, ADR-010 | 7 | SS-12; service tests | TARGET |
| AR-24 | FR-29 | `LeaseTimeline`, `end_date` | ST-05 | 7 | End-date test | TARGET |
| AR-25 | FR-19 | `rental_applications` | WF-05, ST-03 | 5 | SS-08 | TARGET |
| AR-26 | FR-32 | client payments view | SEQ-04 | 8 | SS-14 | TARGET |
| AR-27 | FR-35, FR-36 | `maintenance_*` | WF-09, ST-07 | 9 | SS-15 | TARGET |
| AR-28 | FR-25, FR-26, FR-27 | `leases.created_by_user_id`, contract hash | WF-07, UC-13 | 7 | SS-11 | TARGET |
| AR-29 | FR-38 | notifications, scheduler | WF-10, ADR-013 | 9 | Notification tests; sent-mail evidence | PARTIAL (email infra) |
| AR-30 | FR-40 | report queries | UC-20 | 10 | SS-16 | TARGET |
| AR-31 | FR-11, FR-41 | kit ops + master data | UC-23 | 2, 10 | SS-17 | EXISTING / TARGET |
| AR-32 | FR-10, FR-22, FR-39 | receptionist permissions, `inquiries` | SEC-01, UC-22 | 3, 6, 9 | Role test | TARGET |
| AR-33 | FR-17 | `created_by_user_id`, `assigned_specialist_id`, `managed_by_user_id` | DB-02a/b | 3, 4 | Report SS-16 | TARGET |
| AR-34 | — | Permission separation only (UD-08) | SEC-01 | 2 | Documented limitation | UNRESOLVED |
| AR-35 | — | This package + real artefacts | `compliance-and-templates.md` | all | See that file §1 | IN PROGRESS |
| AR-36 | — | Prototype + screenshots | `ui-design.md` §6 | before 3 | Prototype approval, SS-01..17 | **UNKNOWN** |
| AR-37 | — | AI-use boundary | `compliance-and-templates.md` §2 | all | Instructor reply; AI log | OPEN |

## Reverse check: design items with no assignment requirement

| Item | Why it exists | Keep? |
|---|---|---|
| `property_matches` table | Persist matcher output (AR-19) and avoid renotification | Keep |
| `inquiries` | AR-32 mentions inquiries and ticket routing | Keep as Could |
| Deposit refund workflow | Tenancy-law deposit protection (R-07), AR-22 deposit tracking | Keep as Should |
| `branches.code` | Assignment names Branch 1–3 | Optional |
| Council registration fields | Legal source R-07 (unverified) | Keep nullable |
