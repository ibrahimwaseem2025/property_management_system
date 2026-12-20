# HOUSING_4_RAAJJE — Architecture Documentation Package

**Project:** HOUSING_4_RAAJJE property management system (Laravel 13 · Vue 3 · Inertia · PostgreSQL/Redis in production, SQLite in tests)
**Code branch audited:** `hase03-r2-property-foundation` (HEAD `b210876`, which includes Phase 01 geography, Phase R1 profiles, Phase R2 property foundation and Phase R3 listings)
**Audit date:** 2026-12-16
**Status:** documentation package — no application code, configuration, migration, test or Git state was changed.

---

## 1. What this package is

This package documents the system as it actually exists in the repository, and labels everything that does not exist yet. It follows the assignment requirements for technical documentation (Reports A–D) and adds modelling material that supports them.

The package does **not** claim that planned work is implemented. Every diagram, table and use case carries one of these status labels:

| Label | Meaning |
|---|---|
| **Implemented** | Code, migration and (where applicable) tests exist in the repository. |
| **Partially implemented** | Some layers exist (for example database and service) but the full user-facing feature does not. |
| **Planned** | Described in an approved design document (`docs/database_schema/`) but no code exists. Phases R1–R9 are now implemented — see `docs/phases/*/PHASE-LOG.md`. |
| **Proposed** | This package recommends it; it is not in the code or an approved design. |
| **Unclear** | Sources conflict or the requirement is undefined. |
| **Deprecated** | A design that was replaced by a later decision. Do not use it. |

---

## 2. File index

| File | Purpose |
|---|---|
| `assignment-analysis.md` | Extract and analysis of `docs/assignment/Assignment_Descriptions.docx` (roles, features, requirements, ambiguities). |
| `01-architecture-audit.md` | Evidence register: what exists in code, what is design-only, what conflicts, what is ambiguous. |
| `02-conceptual-and-domain-model.md` | Global modelling: system context, conceptual entities, domain class model. |
| `03-role-model.md` | Role-specific modelling: actors, permission matrix, use-case overview per role. |
| `04-domain-implementation-traceability.md` | Ten-layer traceability from requirement to code for every implemented domain, and the gaps for planned domains. |
| `05-cross-domain-workflows.md` | End-to-end workflows across domains, with sequence diagrams and status. |
| `assignment-report-a-conceptual-diagram.md` | **Report A** — Conceptual diagram. |
| `assignment-report-b-data-dictionary.md` | **Report B** — Data dictionary. |
| `assignment-report-c-relational-schema.md` | **Report C** — Relational schema (ER diagram + keys). |
| `assignment-report-d-use-cases.md` | **Report D** — Detailed use case tabulations. |
| `assignment-evidence-status.md` | **Reports E and F** status: Scrum meeting logs and application screenshots. |

---

## 3. Implementation status at a glance

| Capability | Status | Main evidence |
|---|---|---|
| Authentication, password reset, email verification, 2FA | Implemented | `config/fortify.php`, `app/Domains/Auth/`, `tests/Feature/Auth/` |
| Mandatory MFA for administrative roles when setting is on | Implemented | `EnsureTwoFactorConfirmed` in the web middleware group (`bootstrap/app.php`) |
| Role-specific self-registration as Owner or Client; staff admin-provisioned | Implemented | `CreateNewUser`, `tests/Feature/Auth/H4rRegistrationTest.php` |
| Workspaces, membership, team-scoped RBAC | Implemented | `app/Domains/Workspaces/`, `app/Domains/Access/`, `RoleAndPermissionSeeder` |
| Branches (Malé, Hulhumalé, Villingili) and staff assignment | Implemented | `app/Domains/Branches/`, `database/seeders/BranchSeeder.php` |
| Geography reference data and branch service areas | Implemented | `app/Domains/Geography/`, `branch_service_areas` table |
| Owner and client profiles, identity registry, client preferences | Implemented | `app/Domains/Profiles/`, Phase R1 docs |
| Property registration workflow, properties, units, ownerships, agreements, media | Implemented | `app/Domains/Property/`, routes in `routes/workspace.php` |
| Listings (publication lifecycle, search scope, history) | Partially implemented | Models, enum, service, policy, seeder and tests exist; no controller, route or page yet (R3-D2) |
| Role-specific dashboards from `docs/role_requirements/` | Planned | Only the generic `/dashboard`, `/home` and `/admin` pages exist |
| Inquiries, matching, applications | Implemented (R4) | `docs/phases/phase_09_validation/PHASE-LOG.md`; design `docs/database_schema/SCHEMA-RECONCILIATION.md` §4.D |
| Viewings and feedback | Planned (R5) | Roadmap §3 R5 |
| Leases, contract versions, digital sign-off | Planned (R6) | Roadmap §3 R6 |
| Rent, payments, deposits, fees, payouts | Planned (R7) | Roadmap §3 R7 |
| Maintenance requests and business-context chat | Planned (R8) | Roadmap §3 R8 |
| Automated SMS/email alerts for lease renewal, rent payment, maintenance (FR-2) | Planned | Generic notification system exists; no lease/payment/maintenance events or SMS exist |
| Payment gateway and e-signature providers | Unclear | No provider chosen; nothing implemented |
| Branch-level access restriction for Branch Manager | Unclear / deferred | Recorded as deviation UD-01; workspace-scoped authorization only |

---

## 4. Evidence rules

- Sources are the repository itself: migrations, models, services, controllers, routes, seeders, tests, and phase documents in `docs/phases/`.
- Where a statement comes from a design document and not from code, the text says "design" or "planned".
- Where two documents disagree, `01-architecture-audit.md` states both and gives a disposition.
- No external academic citation is invented. Diagram notation is standard UML 2.5 / Crow's Foot ER, implemented with Mermaid so GitHub and most Markdown viewers render it.

---

## 5. Known limitations of this package

1. The R4–R9 domains are designed only. Their diagrams and tables in Reports B and C are marked Planned and must not be read as existing structure.
2. The role-specification documents in `docs/role_requirements/` were written before the phase work; many pages and features in them are not implemented and some conflict with the approved database design (see `01-architecture-audit.md` §4).
3. The repository baseline recorded in the R3 phase log reports 983 passing Pest tests, Pint clean, PHPStan 0 errors, vue-tsc clean and Vitest 252 passed. This documentation session did **not** re-run the test suite; those numbers are quoted from `docs/phases/phase_04_listings/PHASE-LOG.md` §6.
4. Application screenshots and Scrum logs are team submission artefacts. Only four screenshots exist in `docs/screenshots/`; no Scrum log exists in the repository. See `assignment-evidence-status.md`.
