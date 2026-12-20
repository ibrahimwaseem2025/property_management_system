# 06 — Checkpoint 2 Audit Supplement & Checkpoint 3 Diagram Selection Plan

**Status:** New supplement. It does **not** modify, supersede or duplicate the existing
files `README.md`, `assignment-analysis.md`, `01-…` … `05-…`,
`assignment-report-a…d…md`, `assignment-evidence-status.md`. Where this file disagrees
with an existing file, it says so explicitly and cites evidence; the existing file is
left as its author wrote it.

**Baseline:** branch `hase03-r2-property-foundation`, HEAD `b210876`.
**Approach approved by the project owner:** gap‑fill supplement only (existing files
untouched) + planned‑domain diagrams, every one labelled **Planned**.

---

## 1. Checkpoint 2 — audit of the existing package against code (summary)

The existing package (12 files, ~2,600 lines) was re‑read in full and spot‑checked
against `app/Domains/*`, `database/migrations/`, `routes/workspace.php`,
`docker-compose.yml`, `docker/supervisord.conf` and the approved schema documents (`docs/database_schema/`).
Findings:

| # | Existing claim | Verification in this session | Disposition |
|---|---|---|---|
| V1 | `assignment-analysis.md:5` — DOCX has "126 paragraph blocks, 7 Heading‑1 sections" | Independent extraction: **124** direct `w:p` paragraphs in `word/document.xml` body (plus table cell paragraphs = 126 blocks if cells are counted); Heading‑1 count is 8 including the unnumbered `Conclusion` between §3 and §4 | Minor counting difference, immaterial. **Not edited** — recorded here only. |
| V2 | `01-architecture-audit.md:61` — Listings have models/service/policy/seeder/tests, no controller/route/page | Verified: `app/Domains/Listings/` contains only `Enums, Exceptions, Models, Policies, Services` — no `Http/` directory; no listing routes in `routes/workspace.php` | Confirmed. Status **Partially implemented** stands. |
| V3 | `01-architecture-audit.md:84` (C7) — roadmap moved to the root `docs/` path (file later removed from the repository; see `docs/decisions/DECISIONS.md` D-3) | Verified in `git status` (`D` old path, `??` new path) | Confirmed; both citations in the package resolve to the same content. |
| V4 | `01-architecture-audit.md:5` — tree contains "untracked `docs/project_docs.zip`" | `git status --short` shows only the roadmap move and `?? docs/architecture/`; no `project_docs.zip` is listed | **Discrepancy (low impact):** that archive is absent from the current tree (or ignored). Flagged here; `01-…` line 131 repeats the reference. Do not cite the zip as evidence. |
| V5 | `02-…:54` — solid external links (PostgreSQL, Redis, mail, Reverb) implemented; SMS/payment/e‑signature dashed = planned | Verified: `.env.example` sets `CACHE_STORE=redis`, `QUEUE_CONNECTION=redis`, `BROADCAST_CONNECTION=reverb`; `docker-compose.yml:29-68` defines postgres/redis/mailpit/gotenberg; no SMS/payment/signature provider in `composer.json` scope checked | Confirmed. |
| V6 | `03-role-model.md:4` claims "UML use case diagrams (Mermaid)" | The diagrams at `03-role-model.md:30` and `:166` are Mermaid `flowchart`s with actor/use‑case boxes — they follow UML *intent* but are not UML use‑case notation (no system boundary, no `«include»`/`«extend»`) | **Gap.** Supplement 2 (`supplements/role-use-case-and-activity.md`) supplies a boundary‑correct use‑case diagram and states the Mermaid limitation honestly. |
| V7 | Prompt Report names A–D (System Architecture / Role‑Based / Domain / Phase Traceability) | Existing `assignment-report-a…d` use A–D for the *assignment's* items (conceptual diagram, data dictionary, relational schema, use cases). The prompt's A–D content is spread across `01`–`05` | **Naming collision.** `supplements/report-mapping-and-traceability.md` maps both nomenclatures so neither is confused with the other. Existing filenames are kept. |
| V8 | `04-…` ten‑layer traceability, `05-…` five sequence diagrams, `02-…` class + 3 state models | Spot‑checked against domain directories and migrations (`ls app/Domains`, `ls database/migrations`): Geography/Branches/Profiles/Property/Listings tables and modules match | Confirmed. No component, activity, container or deployment diagram exists — see §2. |
| V9 | Branch‑level authorization deferred (UD‑01, `01-…:68-70`) | No branch scoping found in policies/routes checked; queries are workspace‑scoped via `BelongsToWorkspace` | Confirmed **Unclear/deferred**. Never model branch restriction as implemented. |

Unresolved conflicts carried forward unchanged: C1–C8 in `01-architecture-audit.md:74-85`
(Phase‑2 global profiles deprecated vs R1; districts deprecated vs islands/local_areas;
role dashboards planned; single‑owner model deprecated vs dated ownerships; amenities
unclear; roadmap path; branch naming). This supplement invents no reconciliation.

## 2. Checkpoint 3 — diagram selection table

Rule applied: a diagram is proposed only if it answers a question no existing diagram
answers, with evidence. "Existing" = already in the 12 files (referenced, not redrawn).

| # | Diagram | Notation | Modelling question | Evidence | Target file | Priority | Status |
|---|---|---|---|---|---|---|---|
| D1 | System Context (C4 L1) | Flowchart (C4‑style) | Who/what outside the boundary interacts? | `02-…:9-56` | — (existing) | — | Implemented (solid) / Planned (dashed) |
| D2 | Conceptual diagram (Assignment A) | Flowchart | Overall structure for submission | `assignment-report-a…md` | — (existing) | — | Implemented |
| D3 | Domain class model | UML class diagram | Persistent entities + associations | `02-…:115-280`; migrations `2026_06_02_*`…`2026_06_10_*` | — (existing) | — | Implemented |
| D4 | Relational schema (Assignment C) | Crow's Foot ERD | Tables, PK/FK, cardinality | `assignment-report-c…md` | — (existing) | — | Implemented |
| D5 | Property‑registration, listing‑publication, profile states | UML state machine | Implemented lifecycles | `02-…:294-346`; `PropertyLifecycle`, `ListingLifecycle`, `ProfileLifecycle` | — (existing) | — | Implemented |
| D6 | Registration/login/MFA, property approval, profile verify, listing publish/search + planned rental chain | UML sequence | Component interaction over time | `05-…:13-194` | — (existing) | — | Implemented / Partial / Planned resp. |
| D7 | **Container architecture (C4 L2)** | C4 container (flowchart rendering) | Which runtime containers exist and how do they communicate? | `docker-compose.yml:1-68`; `docker/supervisord.conf` programs php‑fpm/nginx/vite/reverb/horizon/pulse‑check/pulse‑work/scheduler; `.env.example` redis queue/cache/broadcast | `supplements/container-and-deployment.md` | **High** (missing) | Implemented |
| D8 | **Deployment diagram** | UML deployment (node rendering via flowchart) | Which physical nodes host which artefacts? Dev vs prod topology | `docker-compose.yml`; `Dockerfile` (supervisor entrypoint); Mailpit/Gotenberg services; SQLite‑in‑tests note (`AGENTS.md`) | `supplements/container-and-deployment.md` | **High** (missing) | Implemented (dev compose); production single‑host shape **Proposed** — labelled |
| D9 | **Use‑case diagram with system boundary** | UML use case (Mermaid has no native use‑case type — see §3) | Which actor invokes which function, with `«include»`/`«extend»`? | `03-…:86-113` permission matrix; `assignment-report-d…md` UC‑01…UC‑14; `RoleAndPermissionSeeder` | `supplements/role-use-case-and-activity.md` | **High** (missing) | Implemented + Planned split in two diagrams |
| D10 | **Activity: property registration → approval → listing** | UML activity (swimlanes) | Business workflow, decisions, alternative paths | `05-…` §2 sequence (technical view); `PropertyLifecycle.php` gates BR‑14/BR‑20 | `supplements/role-use-case-and-activity.md` | Medium | Implemented (business view complements `05`) |
| D11 | **Activity: acquisition → viewing → application** | UML activity (swimlanes) | Client journey with receptionist routing and feedback loop | Approved design, R4–R5 (`docs/database_schema/SCHEMA-RECONCILIATION.md` §4.D–§4.E); Report D UC‑08/09/10 | `supplements/role-use-case-and-activity.md` | Medium | **Planned** |
| D12 | **Activity: lease execution → first payment** | UML activity | Dual sign‑off, activation transaction, FR‑1/FR‑2 points | Roadmap R6–R8 (`:130-170`); Report D UC‑11/12/13 | `supplements/role-use-case-and-activity.md` | Medium | **Planned** |
| D13 | **Component: platform (Auth/Workspaces/Access/Modules)** | UML component | Responsibilities + dependencies of kit platform | `04-…:27-55`; domain dirs `Access/Auth/Users/Workspaces/Modules` | `supplements/domain-component-and-lifecycle.md` | Medium | Implemented |
| D14 | **Component: housing implemented (Geography/Branches/Profiles/Property/Listings)** | UML component | Same, for housing domains; shows Listings HTTP gap | Domain dirs; `routes/workspace.php:218-281` (branches/owners/clients routes, no listings) | `supplements/domain-component-and-lifecycle.md` | Medium | Implemented / Partial (Listings) |
| D15 | **Component: planned R4–R8 domains** | UML component (dashed) | Intended responsibilities before code exists | Roadmap §3 R4–R8 service/class names (`Acquisition\*`, `Viewings\*`, `Leases\*`, `Finance\*`, `Maintenance\*`) — **design names, not files** | `supplements/domain-component-and-lifecycle.md` | Medium | **Planned** |
| D16 | **State machines: inquiry, application, viewing, lease, payout, maintenance** | UML state machine | Lifecycles the roadmap defines but no diagram shows | Roadmap `:106` (inquiry/application lifecycles, BR‑33), `:120` (viewing complete/cancel/no_show), `:134` (lease draft→pending→awaiting_signatures→active), Report B §4.4 payout `calculated|approved|paid|void`, `:162` maintenance triage/assign/progress/resolve/close | `supplements/domain-component-and-lifecycle.md` | **High** for lease/application; Medium others | **Planned** (state names from roadmap/Report B; marked Proposed where a name is inferred) |
| D17 | Prompt Reports A–D mapping + phase traceability index | Tables (no diagram) | Where does each required report live; R1–R9 vs assignment A–F | `01`–`05`, assignment reports, roadmap §2 | `supplements/report-mapping-and-traceability.md` | **High** (orientation) | Implemented (this package) |

### 2.1 Diagrams deliberately NOT created — and why

| Not created | Reason |
|---|---|
| Per‑role sequence diagrams (7 roles × sequence) | `05-…` already sequences the meaningful operations. Dashboard navigation (the role‑spec pages) is not component interaction; a sequence per page would be decoration. |
| Per‑role state machines | Roles do not have lifecycles in evidence; `users`/`profiles` states already modelled in `02-…` §4.3. |
| "Role architecture diagram" per role | No established notation; would duplicate D9 + permission matrix (`03-…:90-108`). |
| Class diagram for planned R4–R8 | Would be invented from table names — exactly the ERD≠class confusion to avoid. Planned *component* diagram (D15) + ER fragment in Report C §6 are the honest artefacts. |
| ERD redrawn any wider | Report C already covers implemented tables; platform/kit tables are catalogued there §5 without a diagram. A mega‑ERD would be unreadable. |
| State machine for `payments` | Roadmap mandates an **append‑only ledger** (`PaymentRecorder`, no update/delete). Modelling invented payment states would contradict the design. Rent schedules have *derived* paid/overdue status — noted, not drawn as a lifecycle. |
| Deployment with invented cloud services | Only `docker-compose.yml` topology is evidenced. Anything beyond (load balancer, managed PG) is labelled **Proposed** in D8 text, never drawn as fact. |
| Scrum logs (Assignment E) / new screenshots (Assignment F) | Team artefacts; fabricating them would be academic dishonesty. `assignment-evidence-status.md` already records the gap. |

## 3. Notation decisions and Mermaid limitations

- **Mermaid** renders the package (GitHub‑friendly). It natively supports `sequenceDiagram`,
  `stateDiagram-v2`, `classDiagram`, `erDiagram`, `flowchart` — all used correctly above.
- **No native UML use‑case diagram type exists in Mermaid.** D9 therefore uses `flowchart`
  but follows UML use‑case *conventions*: system‑boundary rectangle, actor nodes outside,
  use‑case ovals approximated by stadium/rounded nodes labelled `UC‑n`, dashed
  `«include»`/`«extend»` connectors. For a submission‑grade figure, re‑draw D9 in
  PlantUML (`usecase` diagram) or diagrams.net — the *model* (actors, boundary, includes)
  transfers unchanged. This limitation is stated in the diagram's own file.
- **C4** is rendered as labelled `flowchart`s (Mermaid has no C4 syntax); container
  boundaries, technology labels and dashed planned links follow C4 conventions.
- **Deployment** likewise uses node‑style `flowchart` subgraphs; it is presented as
  "UML deployment (rendered)", not as native Mermaid deployment syntax.

## 4. Missing information that blocks fuller modelling (unchanged from `01`)

1. **UD‑01** — branch‑level authorization semantics undecided (`01-…:68-70`). No diagram
   may draw branch restriction as implemented.
2. **External providers unnamed** — SMS, payment gateway, e‑signature (FR‑2, assignment §2.D).
3. **Scrum logs (E) and most screenshots (F)** — team‑supplied only.
4. **Prototype approval record + 80% consistency evidence** — assignment §6; not in repo.
5. **Exact planned state vocabularies** for inquiry/application (roadmap references ST‑03,
   ST‑07 without enumerating every state in the sections read) — D16 marks inferred
   states **Proposed**.
