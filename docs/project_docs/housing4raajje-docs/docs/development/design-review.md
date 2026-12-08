# Final Design Review, Cross-Validation and Z.ai Readiness

Review date: 2026-12-08. Reviewer: source-corrected documentation review.

## 1. Validation performed

| Check | Method | Result |
|---|---|---|
| Mermaid syntax | Manual cross-document review; Mermaid CLI could not be completed in this environment | **Not claimed parsed.** Render in Mermaid Live/GitHub for visual validation |
| PlantUML (FUN-01) | `plantuml -checkonly` validation | Passed syntax validation |
| Schema ↔ dictionary ↔ ERD | Script compared table names and ERD attribute names against the dictionary | Consistent. Only expected differences (kit tables `workspaces`, `users.id`, `file_items` documented as existing/changes) |
| Rule IDs referenced exist | Manual | BR/UD/ADR/SR ids used in other docs exist; re-check after edits |
| Existing vs target claims | Manual | Only branches/branch_user/branch module and kit features are tagged existing; all else `[TARGET]` |
| Facts about code | Source verification | Current migrations, models, routes and BranchController/test inventory were inspected; `[EXISTING]` claims are limited to capabilities evidenced in source |
| Workspace and branch architecture | Source verification | Workspaces remain enabled; `BelongsToWorkspace`, ResolveWorkspace/BindDefaultWorkspace and Phase 1 Branch tables are evidenced |
| Lease version model | Cross-document edit | `lease_versions` is the immutable snapshot; signatures reference `lease_version_id` |
| SYS-04 application/viewing direction | Cross-document edit | Applications lead to possible viewings; a viewing points to property and optionally application |

## 2. Contradictions and tensions found

| # | Tension | Resolution in this package |
|---|---|---|
| 1 | Audit proposed `is_manager` on the pivot; `branches.manager_id` already exists | ADR-005 keeps `manager_id` only (avoid two sources of truth). **Needs your approval (UD-01)** |
| 2 | Assignment says "multi-tenant" but describes one company | ADR-001/002: tenant-capable system, one tenant, branches as data |
| 3 | Assignment lets owners "flag as Rented"; a lease also sets Rented | UD-05: system-set from lease; owner requests staff for off-platform rentals |
| 4 | "Standardized feedback metric" *and* "unstructured comments" | Both: reason lookup + free text + owner-safe summary |
| 5 | "Client Applications" queue ambiguous | UD-04: both registration checks and rental applications |
| 6 | Receptionist may "update contact profiles" but must not see identity/finance | Field-level matrix (BAC-08) |
| 7 | Assignment asks for sex/DOB; tenancy law (bill-stage source) prohibits discrimination | BR-15: stored, never used in decisions |
| 8 | Brief lists "Property availability" as a table | Rejected as over-engineering (status column) |
| 9 | Phase 1 grants `manage branches` to Editor, an unmapped role | UD-02 |
| 10 | Route names: `branches.index` (branches.md) vs `workspace.branches.*` (audit) | Verify in `routes/workspace.php`; docs use neutral names |
| 11 | Chat/member lists authorise by shared workspace membership | Would expose external users; SR-17/18, ADR-003/012 |
| 12 | Phase plan disables Equipment in Phase 2, but UD-18 needs approval | Do it only after approval |
| 13 | Assignment mentions salary oversight | UD-08: out of scope unless you say otherwise |

## 3. Updating the older baseline docs (do not overwrite)

Add this banner at the top of `system-flow.md`, `database-schema.md`, `class-diagram.md`, `sequence-diagrams.md`:

```
> **Baseline notice (2026-12-07):** This document describes the starter kit before Phase 1.
> Branch module (`branches`, `branch_user`) now exists; see docs/architecture/baseline-existing.md.
> Statements that "no branch table exists" are superseded.
```

Then regenerate `database-schema.md` and `class-diagram.md` from the final code after Phase 2.

## 4. Z.ai readiness report: ambiguities that could cause wrong implementation

Reviewed as if I were the agent about to start Phase 2.

| Ambiguity | Risk | Needed to resolve |
|---|---|---|
| Kit's exact Laravel/Spatie versions and Spatie teams config | Wrong API calls | Agent must read `composer.lock` first |
| How `file_items` tags image vs document, and quota behaviour for external users | Incorrect file policy | Inspect `FileItem`, `FileOwner` |
| Whether the chosen Workspace configuration preserves isolation and works with chat/dashboard/files | Broken routes or cross-tenant assumptions | Keep `WORKSPACES_ENABLED=true`; run one-workspace integration and isolation tests |
| Exact district list and the district → branch mapping | Auto-assignment is wrong | **Business input needed** |
| Phone verification and SMS provider | Registration flow blocked | Decide email-only / manual phone verification for the coursework |
| Fee model | Earnings wrong | UD-03 |
| Seeded feedback reasons wording | Charts meaningless | Confirm with a real example from the assignment ("Little expensive") |
| Production DB engine and partial-index support on SQLite test engine | Migration fails or constraint absent | Test both |
| Whether Phase 1 branch tests assume workspace admin only | Regressions when policies tighten | Update tests in Phase 2 |
| Prototype status and screens | UI rework | UD-19 |
| Notation of enums (backed enum class names, folders) | Inconsistent code | Follow kit naming; inspect `Branch` |

**Overall:** the design is implementable for Phases 2–5 once UD-01, UD-02, UD-18, UD-19 and the district list are settled. Phases 6–10 can start from this design but UD-03, UD-05, UD-06, UD-09/10 should be settled before Phase 7.

## 5. Decisions that need your approval (ordered)

1. UD-19 Prototype approval status (assignment gate).
2. AI-use: ask your instructor about agent-written code and about Phase 1 (UD-new, `compliance-and-templates.md`).
3. UD-01 Branch authorization model (ADR-005).
4. UD-02 Role mapping (ADR-004).
5. UD-18 Remove demo Equipment modules.
6. UD-05 Rented semantics.
7. UD-06 Manager approves leases.
8. UD-03 Fee model.
9. UD-09 / UD-10 Legal claims for signatures and council registration (verify the statutes).
10. District → branch mapping data.

## 6. Known limitations of this package

- The source review did not add implementation code or change migrations; some target-domain entities remain documented only, not implemented.
- Research on rental workflow, viewing, lease lifecycle, payment and maintenance practice is not backed by peer-reviewed sources (`research/research-summary.md` §1).
- Maldivian legal points rely on secondary sources and one government press release; no statute text was read.
- The diagram set is large; for the report, select by priority "H" in `diagrams/catalogue.md` and redraw in your own style.
