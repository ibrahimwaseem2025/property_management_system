# Research Summary

Purpose: record what was actually read, what it says, and how it changed the design. Findings are paraphrased. Nothing below is cited unless the page was opened during this work (2026-12-07).

## 1. Honest coverage statement

| Area requested | Researched from credible sources? | Notes |
|---|---|---|
| Laravel authorization (gates/policies) | Yes | Official docs |
| Spatie teams (roles scoped by team) | Yes | Official docs |
| Multi-tenant isolation, access control | Yes | OWASP cheat sheets |
| Maldives e-signature law | Partly | Secondary summaries only; statute text not read |
| Maldives residential tenancy law | Partly | Government press release + one secondary bill overview |
| Maldives data protection | Yes (status only) | Draft bill, not enacted per sources found |
| PostgreSQL partial unique indexes | Yes | Official docs |
| Usability heuristics | Yes | NN/g |
| Normalisation, UML, Scrum, Laravel Fortify/notifications/queues/encryption, ISO 25010, requirements-engineering standards | **No** | Used as general background. Look them up in the official docs before citing them in your report |
| Property-management / rental-workflow, viewing, lease-lifecycle, payment, maintenance process literature | **No** | The workflows are derived from the **assignment text** plus general practice. I did not find or read peer-reviewed sources in this pass. If your report needs academic references for these, that is a separate research task |

## 2. Findings and design impact

### R-01 — Gates vs policies (Laravel)
- **Source:** Laravel Authorization docs, https://laravel.com/docs/master/authorization
- **Finding:** Gates suit actions not tied to a model; policies organise authorization around a specific model/resource. Applications normally mix both. A `Gate::before` hook can grant everything to a user type. Failed `authorize` calls become HTTP 403.
- **Impact:** New modules use **policies** for resource checks (ADR-016). The starter kit's `Gate::before` for `is_super_admin` is kept but restricted to platform operators, because it silently bypasses every branch rule (see ADR-004).
- **Limitation:** The kit's convention is controller-level `canManageX()` checks (audit §4). Policies are a deliberate, documented deviation.

### R-02 — Spatie teams
- **Source:** Spatie laravel-permission, Teams permissions, https://spatie.be/docs/laravel-permission/v8/basic-usage/teams-permissions (v5/v6/v7 pages also read)
- **Finding:** With teams enabled, roles/permission assignments carry a team id; the same role name can exist per team. Switching the active team requires `setPermissionsTeamId()` and clearing cached relations. Roles created without a team id take the default.
- **Impact:** Supports ADR-001. If each branch were a workspace/team, every role would multiply 3× and cross-branch staff (a requirement) would need three role assignments plus context switching. Keeping one team (the company) and putting branches in data keeps the role model simple.
- **Limitation:** The kit's Spatie version was not stated. Confirm before coding.

### R-03 — Multi-tenant isolation
- **Source:** OWASP Multi-Tenant Application Security Cheat Sheet, https://cheatsheetseries.owasp.org/cheatsheets/Multi_Tenant_Security_Cheat_Sheet.html
- **Finding:** Key risks are cross-tenant leakage and IDOR via manipulated IDs. ORM-level filtering is described as defence in depth, not a complete isolation boundary. PostgreSQL Row-Level Security is an option, but superuser/`BYPASSRLS` roles bypass it. Isolation must be tested, not assumed.
- **Impact:** Isolation is layered (middleware → policy → query scope → DB constraints) and **every phase must include isolation tests** (SEC-04, NFR-S03). RLS is recorded as an optional later hardening, not a Phase 2 requirement.
- **Limitation:** Branches are a sub-organisational boundary inside one company, not hostile tenants, so full RLS is probably over-engineering for this project.

### R-04 — Authorization principles
- **Sources:** OWASP Authorization Cheat Sheet (https://cheatsheetseries.owasp.org/cheatsheets/Authorization_Cheat_Sheet.html); OWASP Developer Guide access-control checklist (https://owasp.org/www-project-developer-guide/draft/design/web_app_checklist/access_controls)
- **Finding:** Enforce least privilege (horizontally and vertically), deny by default, validate permissions on every request, use a single central mechanism, fail securely, log authorization events, and write tests that prove the designed permission matrix is enforced. Missing even one check can be enough for compromise.
- **Impact:** Role-permission matrix (SEC-01) is the single source of truth and becomes a generated test (SR-04). Every route-bound model goes through a policy. Authorization failures are logged (SR-12).

### R-05 — Object-level authorization (BOLA)
- **Source:** Microsoft Tech Community article referencing OWASP API Security Top 10 2023 (API1:2023), https://techcommunity.microsoft.com/blog/AzureArchitectureBlog/who-can-see-this-record-designing-reusable-access-control-lists-for-azure-micros/4575167 *(secondary source)*
- **Finding:** Any endpoint that accepts an object identifier must check the caller's right to that specific object; comparing a token user id with a request parameter covers only some cases.
- **Impact:** Owner/client portal endpoints must check *ownership of the object*, not just "is an owner" (rule family BR-6x, SR-05).

### R-06 — Maldives Electronic Transactions Act
- **Sources:** Summary at https://regulations.ai/regulations/RAI-MV-NA-LAWNO22-2022 and law-firm note https://apexlaw.co/?p=3347 *(both secondary)*
- **Finding:** Electronic Transactions Act (Law No. 2/2022) was ratified in April 2022 and gives legal recognition to electronic records and signatures, aligned with UNCITRAL-style principles.
- **Impact:** Makes an in-app signature a reasonable design direction (ADR-010). **Not established:** whether tenancy agreements are an excluded matter, or which signature type is needed. Marked UD-09 for legal confirmation. Do not tell examiners the signature is "legally binding" until checked.

### R-07 — Maldives Residential Tenancy Act
- **Sources:** President's Office press release, 18 Nov 2021, https://presidency.gov.mv/Press/Article/25807 (primary); CTL Strategies overview of the *Bill* https://www.ctlstrategies.com/wp-content/uploads/2020/06/20200624-Overview-of-Residential-Tenancy-Bill.pdf (secondary, bill stage)
- **Finding (primary):** Residential Tenancy Act, Act No. 21/2021, ratified 18 Nov 2021 and in force; covers a prescribed renting procedure, landlord/tenant rights, **protection of security deposits**, and dispute mechanisms. **Finding (secondary, bill text):** agreements of six months or more must be written and registered at the local council; landlords may not discriminate.
- **Impact:** (a) Security deposits are tracked as a separate liability (BR-58). (b) Lease has `council_registration_ref` / `council_registered_on` (UD-10). (c) Client `sex` and `date_of_birth`, which the assignment asks for, **must not drive matching or approval** (BR-15). (d) Written-agreement requirement supports generating a contract document (FR-1).
- **Limitation:** The bill overview may differ from the enacted text. Read the Act before relying on the six-month/registration rule.

### R-08 — Maldives data protection
- **Sources:** ppc.land report (May 2026) https://ppc.land/maldives-bill-sets-mvr-10-million-cap-on-data-protection-fines/ ; Chambers "Doing Business In… 2026" https://gpg-pdf.chambers.com/Doing-Business-In-2026/643/
- **Finding:** At the time of those sources the Maldives had no single comprehensive data-protection statute; a bill was before Parliament. The Constitution (Art. 24) recognises respect for private life and communications.
- **Impact:** Privacy-by-design without waiting for the law: encrypt National ID and bank fields, mask in UI, minimise what each role sees, define retention (UD-14). **Status may have changed after those articles. Check.**

### R-09 — PostgreSQL partial unique indexes
- **Source:** PostgreSQL docs "Partial Indexes", https://www.postgresql.org/docs/current/indexes-partial.html (and `CREATE INDEX` page)
- **Finding:** A unique index with a `WHERE` predicate enforces uniqueness only among rows satisfying the predicate. Query planning only uses a partial index when the query's condition implies the predicate.
- **Impact:** Used for "one live lease per property" and "one open application per client per property" (physical schema §4). **Limitation:** the kit's test database is SQLite (audit); confirm partial-index support in both engines, and keep a service-level check as the first line of defence.

### R-10 — Usability heuristics
- **Source:** Nielsen Norman Group, 10 Usability Heuristics, https://www.nngroup.com/articles/ten-usability-heuristics/
- **Finding:** Visible system status, error prevention (confirmations), recognition over recall, consistency, minimalist design, helpful error recovery.
- **Impact:** UI guidelines (`ui-ux/ui-design.md` §5): status badges on every lifecycle entity, confirmation dialogs before lease approval/signature/payment reversal, plain-language errors, consistent use of the kit's Command components.

## 3. Items to verify yourself before submission

1. Residential Tenancy Act 21/2021 full text (deposit rules, registration, minimum contents).
2. Electronic Transactions Act 2/2022 (excluded matters, signature requirements).
3. Current status of the Personal Data Protection Bill.
4. Spatie permission and Laravel versions in the kit; SQLite vs PostgreSQL behaviour for partial indexes.
5. Academic sources for workflow design, if your report needs them.
