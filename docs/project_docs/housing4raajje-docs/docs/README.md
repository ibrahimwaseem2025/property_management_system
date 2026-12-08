# HOUSING_4_RAAJJE — Documentation Index

Design package for the HOUSING_4_RAAJJE property management system (Laravel starter kit + Phase 1 Branch module).
Last updated: 2026-12-08 · Package version: 0.2 (source-corrected design baseline)

## 0. Read this first

1. **This package distinguishes evidence from proposal.** `[EXISTING]` and `[PHASE-1]` claims were checked against the Laravel source, migrations and tests. `[TARGET]` items are proposed. `PENDING CONFIRMATION` means a business decision is unresolved.
2. **AI-use notice.** The assignment (§5) restricts AI-generated implementation and warns that technical documentation can also lose marks. This package is a *working draft to study, challenge and rewrite in your own words*. You must be able to explain every diagram, rule and table. See `development/compliance-and-templates.md`.
3. **Prototype gate.** The assignment requires an approved interface prototype *before* development and ≥80% UI consistency in final screenshots. Nothing here satisfies that. See `ui-ux/ui-design.md` §6.

## 1. Status tags (used everywhere)

| Tag | Meaning |
|---|---|
| `[EXISTING]` | Verified starter-kit capability in the current source |
| `[PHASE-1]` | Verified Branch implementation in migrations, model, routes and tests |
| `[TARGET]` | Proposed design for future phases. Not implemented |
| `[UNRESOLVED]` | Needs a decision. Always has a `UD-nn` entry in `requirements/business-rules.md` §3 |

## 2. Reading order

| # | Document | What you get |
|---|---|---|
| 1 | `research/research-summary.md` | Sources actually read, and how each finding changed the design |
| 2 | `requirements/requirements.md` | Actors, assignment requirement list (AR-nn), FR / NFR catalogue |
| 3 | `requirements/business-rules.md` | Business rules (BR-nn) + **unresolved decisions (UD-nn)** |
| 4 | `architecture/baseline-existing.md` | What exists today; what is stale in the older docs |
| 5 | `architecture/target-architecture.md` | System diagrams + subsystem specifications |
| 6 | `database/domain-model.md` | Conceptual / logical ER diagrams, domain class diagram |
| 7 | `database/data-dictionary.md` | Column-level dictionary (type, size, constraint, allowed values) |
| 8 | `database/physical-schema.md` | Relational schema, FK rules, indexes, isolation strategy |
| 9 | `requirements/use-cases.md` | Use-case diagram + tabulations in the assignment's exact format |
| 10 | `workflows/workflows.md` | Activity, sequence and state diagrams |
| 11 | `security/authorization.md` | Role-permission matrix, branch access model, security requirements |
| 12 | `ui-ux/ui-design.md` | Sitemaps, navigation, screen inventory, prototype checklist |
| 13 | `decisions/adr-log.md` | Architecture Decision Records |
| 14 | `development/phase-plan.md` | Dependency map and per-phase specs for Z.ai |
| 15 | `development/compliance-and-templates.md` | Assignment compliance, AI-use boundary, Scrum log template, screenshot plan |
| 16 | `requirements/traceability-matrix.md` | Assignment requirement → design → diagram → phase → evidence |
| 17 | `diagrams/catalogue.md` | Every diagram, its ID, source file and status |
| 18 | `development/design-review.md` | Cross-validation, contradictions, Z.ai readiness report |

## 3. Decisions at a glance

| Decision | Proposal | ADR |
|---|---|---|
| Workspace vs branch | One workspace = the company. Branch = row inside it (`branches`) | ADR-001 (accepted) |
| Owners/clients | Profile-based external identities; external users are not staff membership or branch assignments | ADR-003 |
| Workspace mode | Keep `WORKSPACES_ENABLED=true`; operate one Workspace initially | ADR-002 |
| Branch manager authority | `branches.manager_id` stays the single source of truth; enforced by policies + query scopes | ADR-005 |
| Property status | Two independent fields: `verification_status` and `availability_status` | ADR-006 |
| Money | Append-only `payments` against `lease_charges`; no payment gateway in scope | ADR-009 |
| Signatures | In-app dual signature with hash + audit trail; **legal validity must be confirmed** | ADR-010 |

## 4. Relationship to the older documents

`system-flow.md`, `database-schema.md`, `class-diagram.md`, `sequence-diagrams.md` (starter-kit baseline) are **kept**, but they predate Phase 1 and say "no branch table exists". `architecture/baseline-existing.md` supersedes their branch statements. Do not delete them; add the banner shown in `development/design-review.md` §3.

## 5. Maintenance rules

- One fact, one home: entity columns live only in `database/data-dictionary.md`; rules only in `requirements/business-rules.md`; permissions only in `security/authorization.md`.
- Diagram sources stay inline in Mermaid next to their explanation; `diagrams/catalogue.md` is the index.
- When a phase ships, change `[TARGET]` to `[EXISTING]` only after verifying in code, and log it in the change log below.

## 6. Change log

| Date | Change |
|---|---|
| 2026-12-07 | Initial design baseline created from the assignment, Phase 1 audit and starter-kit docs |
