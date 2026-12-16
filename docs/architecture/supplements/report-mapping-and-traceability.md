# Supplement S4 — Report Mapping (both A–D nomenclatures) & Phase Traceability

**Status:** New supplement (index only — it writes no new analysis; it tells a reader
where each required report already lives and what, if anything, was missing).
**Why this file exists:** there are **two** different "Report A–D" schemes in play and
they collide. *Assignment* A–D = conceptual diagram / data dictionary / relational
schema / use‑case tabulations (DOCX §4). *Prompt* A–D = system architecture / role‑based
analysis / domain implementation / phase traceability. Conflating them in a viva or
report would be an unforced error.

## 1. Assignment §4 (A–F) → where it is satisfied

| Assignment item | Satisfied by (existing, untouched) | Supplement added | Status |
|---|---|---|---|
| A. Conceptual diagram | `assignment-report-a-conceptual-diagram.md`; context in `02-…` §1 | S1 (C4 L2 beneath it) | Implemented |
| B. Data dictionary | `assignment-report-b-data-dictionary.md` (implemented §3 + planned §4) | S3 §4.6 (why payments have no lifecycle) | Implemented |
| C. Relational schema | `assignment-report-c-relational-schema.md` (ERD + keys + planned §6) | — | Implemented |
| D. Use‑case tabulations | `assignment-report-d-use-cases.md` UC‑01…UC‑14 | S2 §§1–2 (diagrams these tables imply) | Implemented |
| E. Scrum meeting logs | `assignment-evidence-status.md` §E — **missing from repo** | — (cannot be generated) | **Missing — team artefact** |
| F. Application screenshots | `assignment-evidence-status.md` §F — 4 PNGs in `docs/screenshots/` | — (partial; housing‑feature shots still needed) | **Partial — team artefact** |
| §6 Prototype (≥80% consistency) | referenced in `assignment-analysis.md:91`, evidence‑status §F | — | **Unclear — no approval record in repo** |

## 2. Prompt Reports A–D → where the content lives

| Prompt report | Primary existing source | Supplement |
|---|---|---|
| **A. System Architecture** (boundaries, stack, tenancy, DB, authz, domains, FE/BE, infra, realtime, testing) | `01-…` (audit/evidence), `02-…` (context/class), Report C (DB) | S1 (container + deployment), `06-…` §1 (audit re‑verification) |
| **B. Role‑Based System Analysis** (responsibilities, use cases, navigation, workflows, authz, cross‑role, gaps) | `03-…` (actors, permission matrix, role surfaces, planned UCs), Report D | S2 (boundary use‑case diagrams + activity workflows) |
| **C. Domain Implementation Analysis** (per‑domain ten layers + dependency/gap analysis) | `04-…` (ten‑layer traceability per domain) | S3 (component structure those tables imply; planned lifecycles) |
| **D. Development Phase Traceability** (requirements → schema → code → remaining work → dependencies → upcoming phases) | `01-…` §§5–6, `04-…` §§3–4, roadmap R1–R9 | This §3 + S3 §3 |

No prompt report required a from‑scratch rewrite: the content existed, scattered.
That scattering — not absence — was the defect this supplement fixes.

## 3. Phase traceability: assignment → roadmap → code (at a glance)

| Roadmap phase | Scope | Code today | Assignment items served |
|---|---|---|---|
| Phase 1 / 01 (pre‑R) | Branches; geography reference data | Implemented (`app/Domains/Branches`, `Geography`) | Branch segmentation (data) |
| Phase 2 (pre‑R) | Roles & profiles v1 — **schema deprecated by R1** (`01-…` C1) | Superseded | RBAC foundation |
| R1 | Identity registry, owner/client profiles, preferences | Implemented | Profile self‑management |
| R2 | Property registrations → properties/units/ownerships/agreements/media | Implemented | Owner listing funnel, verification queue |
| R3 | Listings publication + availability axes | **Partial** (no HTTP/UI, R3‑D2) | Availability toggle, search scope |
| R4 | Inquiries, matching, applications (`reserved` writer) | Planned — no code | Client discovery, matchmaker, verification queue (client side) |
| R5 | Viewings + standardised feedback → owner insights | Planned | Viewing log, rejection reasons, engagement history |
| R6 | Leases, versioned contracts, dual signatures (**FR‑1**) | Planned | Lease execution, sign‑off, timeline |
| R7 | Schedules, append‑only payments, deposits, fees, payouts | Planned | Earnings/payout dashboard, deposit tracking |
| R8 | Maintenance, mediated chat, delivery logs (**FR‑2**) | Planned (generic chat/notify exist) | Maintenance, communication hub, alerts |
| R9 | Integration walkthrough + integrity sweep + docs status pass | Planned | Whole‑system evidence for final report |

Phase dependencies are a chain, not a menu: R4 needs R3's published listings; R5 needs
R4 applications/inquiries; R6 needs R4+R5 outcomes; R7 needs R6 activation; R8 needs
R6 lease context. The R9 integrated walkthrough (roadmap `:176`) is the test that will
eventually prove the chain — until then, every R4–R8 claim in this package is labelled
Planned, however detailed the design.

## 4. Open items that no documentation can close

1. **E (Scrum logs)** and most of **F (screenshots)** — team‑created evidence.
2. **Prototype approval + 80% consistency** — needs the approved prototype artefact.
3. **UD‑01** branch‑level authorization decision (`01-…:68-70`).
4. **Provider choices** (SMS/payment/e‑signature) for FR‑2 and UC11/UC13.
5. **ST‑03/ST‑05/ST‑07 exact state enumerations** — fixed when R4/R6/R8 phase docs are written.

Until those close, the honest submission posture is: A–D complete and evidenced,
E/F partial‑with‑status‑file, prototype gate recorded as `assignment-analysis.md:141-144`
already states. Inventing any of the five would convert a defensible package into a
fabricated one.
