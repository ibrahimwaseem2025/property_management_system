# Diagram Catalogue

Every diagram is editable Mermaid (or PlantUML where noted) inline in the document listed under **Source**. Status: **Drafted** = written in this package; **Needs data** = depends on facts only you/the code can supply; **Later** = planned for after implementation. Priority: **H** must be in the report, **M** should, **L** optional.

| ID | Diagram | Purpose | Main contents | Source | Priority | Status |
|---|---|---|---|---|---|---|
| SYS-01 | System context | Boundaries and external actors | 6 actors, mail/SMS, storage | `architecture/target-architecture.md` §2 | H | Drafted |
| SYS-02 | High-level architecture | Layers and infrastructure | Vue, middleware, services, DB, queue, Reverb | same §3 | H | Drafted |
| SYS-03 | Application component | Modules existing/Phase 1/target | Domain groups | same §4 | H | Drafted |
| SYS-04 | Module dependency | Build order and coupling | Directed dependencies | same §5 | H | Drafted |
| SYS-05 | Deployment | Runtime nodes | Web, Reverb, worker, cron, DB, storage | same §6 | M | Drafted (inferred; **Needs data**) |
| SYS-06 | Workspace and branch tenancy | Tenancy model | Workspace→branches→staff, districts | same §7 | H | Drafted |
| DB-01 | Conceptual ER | Business vocabulary | Entities + verbs | `database/domain-model.md` §2 | H | Drafted |
| DB-02a | Logical ER: organisation and parties | Detailed keys | branches, districts, profiles | same §3.1 | H | Drafted |
| DB-02b | Logical ER: property, viewing, application | Detailed keys | properties…matches | same §3.2 | H | Drafted |
| DB-02c | Logical ER: lease, finance, maintenance | Detailed keys | leases…maintenance | same §3.3 | H | Drafted |
| DB-03 | Physical relational schema | Tables, PK/FK, rules | Text schema, FK table, indexes | `database/physical-schema.md` | H | Drafted (regenerate from DB after build) |
| DB-04 | Data dictionary | Column spec | Types, constraints, values | `database/data-dictionary.md` | H | Drafted |
| DC-01 | Domain class diagram | Behaviour and services | Entities, services, BranchAccess | `database/domain-model.md` §5 | M | Drafted |
| FUN-01 | Use-case diagram (+PlantUML) | Actor–function map | 23 use cases | `requirements/use-cases.md` §1 | H | Drafted |
| FUN-02 | Actor/role overview | Actors, roles, scope | Table | `requirements/requirements.md` §1; `security/authorization.md` §1 | H | Drafted |
| FUN-03 | Use-case specifications | Assignment tabulation | UC-01..23 | `requirements/use-cases.md` §2 | H | Drafted |
| WF-01 | Owner registration | Process | Lanes owner/system/staff | `workflows/workflows.md` | H | Drafted |
| WF-02 | Client registration | Process | | same | M | Drafted |
| WF-03 | Property registration + verification | Process | | same | H | Drafted |
| WF-04 | Discovery, search and match | Process | | same | H | Drafted |
| WF-05 | Rental application | Process | | same | H | Drafted |
| WF-06 | Viewing + feedback | Process | | same | H | Drafted |
| WF-07 | Lease creation, approval, signing | Process | | same | H | Drafted |
| WF-08 | Payments, deposits, payouts | Process | | same | H | Drafted |
| WF-09 | Maintenance | Process | | same | M | Drafted |
| WF-10 | Notifications | Process | | same | M | Drafted |
| WF-11 | Staff and branch management | Process | Phase 1 + additions | same | M | Drafted |
| SEQ-01 | Property submission | Interaction | Owner→policy→service→DB | same | M | Drafted |
| SEQ-02 | Viewing completion | Interaction | | same | M | Drafted |
| SEQ-03 | Lease signing | Interaction | Hash check, activation | same | H | Drafted |
| SEQ-04 | Payment recording | Interaction | Lock, cap, notify | same | M | Drafted |
| SEQ-05 | Owner dashboard data path | Interaction | Anonymised aggregation | same | M | Drafted |
| SEQ-06 | Authorization chain | Interaction | Middleware→policy→BranchAccess | same | H | Drafted |
| ST-01 | Property verification states | Lifecycle | | same | H | Drafted |
| ST-02 | Property availability states | Lifecycle | | same | H | Drafted |
| ST-03 | Application states | Lifecycle | | same | H | Drafted |
| ST-04 | Viewing states | Lifecycle | | same | M | Drafted |
| ST-05 | Lease states | Lifecycle | | same | H | Drafted |
| ST-06 | Charge/signature states | Lifecycle | | same | M | Drafted |
| ST-07 | Maintenance states | Lifecycle | | same | M | Drafted |
| ST-08 | Payout states | Lifecycle | | same | L | Drafted |
| SEC-01 | Role–permission matrix | Access design | 6 roles × resources | `security/authorization.md` §4 | H | Drafted |
| SEC-02 | Workspace/branch/ownership access model | Access design | | same §3 | H | Drafted |
| SEC-03 | Authorization flow | Access design | | same §2 | H | Drafted |
| SEC-04 | Data isolation layers and classification | Access design | | `database/physical-schema.md` §6; `security/authorization.md` §6 | H | Drafted |
| UI-01 | Staff sitemap | Navigation | | `ui-ux/ui-design.md` §1 | M | Drafted |
| UI-02 | Portal sitemap | Navigation | | same §2 | M | Drafted |
| UI-03 | Role-based navigation | Navigation | Table | same §3 | M | Drafted |
| UI-04 | Screen inventory | Screens | S-01..S-34 | same §4 | H | Drafted |
| UI-05 | User journeys | Flows | owner, client, specialist | same §5 | M | Drafted |
| PROTO-01 | Interface prototype (Figma) | Assignment gate | Frames per P-screen | n/a | H | **Needs data: not evidenced** |
| DEP-01 | Phase dependency map | Planning | P1→P10 | `development/phase-plan.md` §2 | H | Drafted |
| ER-REAL | Generated schema diagram from real DB | Report appendix | After migrations exist | tool-generated | M | Later |

## Notation notes
- Mermaid has no UML use-case diagram; FUN-01 provides a flowchart approximation plus PlantUML.
- Mermaid ER diagrams cannot express partial unique indexes or CHECK constraints; those are in the physical schema document.
- State diagrams show allowed transitions only; guard conditions are in business rules.
- Mermaid syntax validation result is recorded in `development/design-review.md` §1.
