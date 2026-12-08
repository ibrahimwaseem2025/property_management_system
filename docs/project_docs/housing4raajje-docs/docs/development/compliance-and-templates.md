# Assignment Compliance and Templates

## 1. What the assignment requires you to submit (§4) vs what this package covers

| Assignment item | Provided here | Still yours to produce |
|---|---|---|
| Conceptual diagram | SYS-01..06, DB-01 | Redraw/adapt in your own style |
| Data dictionary | `database/data-dictionary.md` | Review every field; align with the migrations you actually build |
| Relational schema | `database/physical-schema.md`, DB-02 | Regenerate from the real database at the end |
| Use-case tabulations (exact fields) | `requirements/use-cases.md` | Trim to what you implement |
| **Scrum meeting logs** | Template only (§3) | **Real meetings only. Never fabricated** |
| **Application screenshots** | Plan (§4) | Capture from the running system |
| Prototype approved before development (§6) | Spec only (`ui-design.md`) | **Confirm status; produce/approve prototype** |

## 2. AI-use restrictions (assignment §5): handling

Facts from the assignment: AI may be used for supportive assistance; generating complete modules or the application is not permitted; deductions can apply to implementation, technical documentation and the overall evaluation.

| Activity | My assessment | Reason |
|---|---|---|
| AI explaining a Laravel concept or an error | Likely acceptable | Supportive |
| AI reviewing your design for gaps | Likely acceptable | Supportive |
| AI drafting boilerplate (migrations, factories, test scaffolds) that you review and adapt | Grey area; **ask** | Depends on instructor's definition |
| AI generating whole modules (e.g. an entire lease lifecycle with controllers, services, pages) | **High risk of violating §5** | Matches the prohibited "full module" |
| Submitting AI-written documentation unchanged | **High risk** | Documentation is explicitly assessed |
| This design package | A working draft | You must understand, challenge and rewrite it in your own words; do not paste it as your report |

**Disclosure fact:** Phase 1 (24 files, ~2,250 lines, 22 tests) was produced by an agent per the audit. Decide with your instructor how to treat it: disclose it, rewrite parts yourself, or both. Do not hide it.

**Recommended safeguards**
1. Email your instructor with the specific question ("May a coding agent scaffold X if I review and modify it?") and keep the reply.
2. Keep an AI-use log (template below).
3. Hand-write the core business logic listed in `phase-plan.md` §5.
4. Be able to explain each file, rule and diagram without the document in front of you.

### AI-use log template
| Date | Tool | Task given | What it produced | What I changed / verified | Files affected |
|---|---|---|---|---|---|

## 3. Scrum meeting log template (fill with real meetings only)

> Do not generate or back-fill logs. If a meeting did not happen, there is no entry.

```
Meeting log #__
Date / time / duration:
Sprint:                       Sprint goal:
Participants (names, roles):
Meeting type:  [planning | daily | review | retrospective | supervisor check-in]

Agenda
1.
2.

Progress since last meeting (per backlog item: ID, status, evidence link)
-

Discussion and decisions
-

Blockers / risks
-

Action items (owner, due date)
-

Next meeting:
Signed / acknowledged by:
```

**Suggested sprint ↔ phase mapping (a plan, not a record):** S1 = P2, S2 = P3, S3 = P4, S4 = P5, S5 = P6, S6 = P7, S7 = P8, S8 = P9, S9 = P10 + submission. Adjust to your calendar.

**Product backlog seed:** use FR-ids from `requirements/requirements.md` as backlog items; acceptance criteria AC-n.n from `phase-plan.md` as definition of done.

## 4. Screenshot plan (every item to be captured from the running app)

Rule: each screenshot is captioned with screen ID, role, URL, date. Compare against the approved prototype frame and record a consistency note (aim ≥80%).

| Screenshot | Screen | Role | Phase | Prototype frame ID |
|---|---|---|---|---|
| SS-01 | S-01 Login + MFA | staff | 2 | |
| SS-02 | S-04 Branches with 3 seeded branches | admin | 1/2 | |
| SS-03 | S-05 Staff provisioning | admin | 2 | |
| SS-04 | S-02 / S-03 Registration forms | owner / client | 3 | |
| SS-05 | S-10 Property registration | owner | 4 | |
| SS-06 | S-12 Verification queue | specialist | 4 | |
| SS-07 | S-14/S-15 Search + detail | client | 5 | |
| SS-08 | S-17 Applications queue | specialist | 5 | |
| SS-09 | S-19 Viewing completion form | specialist | 6 | |
| SS-10 | S-20 Owner property dashboard | owner | 6 | |
| SS-11 | S-21 Lease builder + approval | specialist / manager | 7 | |
| SS-12 | S-22 Signing | owner / client | 7 | |
| SS-13 | S-24 Record payment | specialist | 8 | |
| SS-14 | S-25 / S-26 Payments + earnings | client / owner | 8 | |
| SS-15 | S-28 / S-29 Maintenance | client / specialist | 9 | |
| SS-16 | S-32 Branch reports | manager | 10 | |
| SS-17 | S-34 Audit log / backups | admin | 10 | |

## 5. Submission readiness checklist

- [ ] Instructor answer on AI use stored
- [ ] Prototype approved (evidence) and referenced
- [ ] Phase 1 commit recovered and pushed
- [ ] Demo Equipment modules removed
- [ ] Data dictionary matches final migrations
- [ ] Relational schema regenerated from the real DB
- [ ] Use-case tables reduced to implemented scope
- [ ] Scrum logs are real and complete
- [ ] Screenshots captured and compared with prototype
- [ ] Legal claims (e-signature, tenancy registration) verified or removed
- [ ] All UD decisions resolved or documented as limitations
