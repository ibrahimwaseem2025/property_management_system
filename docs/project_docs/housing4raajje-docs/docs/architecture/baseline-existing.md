# Existing Baseline (Starter Kit + Phase 1)

Purpose: source-verified statement of what exists in the current repository.

## 1. Verified-by-documents stack

| Layer | Evidence |
|---|---|
| Backend | Laravel (version not stated), PHP, Fortify (auth, 2FA, password reset), Socialite (OAuth), Sanctum (API tokens), Spatie permission (teams ON), Spatie media library, activity log, Pulse |
| Frontend | Vue 3 SPA via Inertia, pages in `resources/js/Pages`, PrimeVue confirm dialogs, "Command" UI components, i18n (en, no) |
| Realtime | Laravel Echo + Reverb private channels; `ResourceChanged`, `MessageSent` events |
| Data | One shared database; row-level tenancy by `workspace_id` + `BelongsToWorkspace` global scope. PostgreSQL hinted (trigram indexes); SQLite used for tests |
| Tooling | Pest (657 pass / 17 env failures), Vitest 252, vue-tsc, Pint, Larastan, Docker `make test-all` |
| Code layout | `app/Domains/<Domain>/{Models,Http,...}`; routes `web.php` and `workspace.php`; module registry (`modules`, `workspace_module_features`) |

## 2. Existing capabilities `[EXISTING]`

Authentication & verification · ban enforcement · 2FA · OAuth entry · workspace tenancy with picker (`WORKSPACES_ENABLED` on/off; off = `BindDefaultWorkspace`) · team-scoped roles `Admin/Editor/User` · `is_super_admin` platform bypass (`Gate::before`) · files (`file_items`, polymorphic owner, company file links, media) · chat (conversations, messages, attachments, broadcasts) · notifications and mail templates · activity log · backups/ops/health · module registry · dashboards with widget registry · demo `Equipment` and `EquipmentCategory` CRUD (reference lean module).

## 3. Phase 1 `[PHASE-1]` — Branch module

`branches` (workspace FK cascade, name, slug immutable, address, `is_active`, `manager_id` SET NULL) and `branch_user` pivot (composite PK, cascades); `Branch` model with `BelongsToWorkspace` and activity log; `BranchController`; permission `manage branches` (Admin, Editor); module `branch`; Vue pages Index/Show; seeder for Malé, Hulhumalé, Villingili. The controller attaches a manager to the branch staff pivot and guards cross-workspace operations.

Phase 1 limitations (from the audit) that this design addresses:

| Limitation | Addressed by |
|---|---|
| Manager authority is not implemented; Admin/Editor permission checks are broad | ADR-005, `security/authorization.md` |
| Branch-specific authorization and an explicit multi-branch test suite are not implemented | Target branch-authorisation work |
| Slug race → 500 | Phase 2 housekeeping (catch `QueryException`) |
| `update()` cannot change `is_active` | Confirm intent (documented as intentional) |

## 4. Not existing (do not claim in the report)

Properties, owners, clients, applications, viewings, feedback, leases, signatures, charges, payments, payouts, maintenance, inquiries, branch-scoped authorization, district→branch mapping, mandatory MFA, SMS channel, staff-mediated chat. The starter docs themselves state this.

## 5. Stale statements in the older docs

| Doc | Stale statement | Correct as of Phase 1 |
|---|---|---|
| `system-flow.md` | "Explicit branch table … Not implemented" | `branches` + `branch_user` exist `[PHASE-1]`; branch-scoped authorization still missing |
| `database-schema.md` | ER diagram and "no branch table exists" | Add `branches`, `branch_user`; migrations `2026_06_02_100000/100100` |
| `class-diagram.md` | No `Branch` class; `HasFiles` shown on User though text says Workspace and Equipment | Add `Branch`; reconcile `HasFiles` list against code |
| `sequence-diagrams.md` | Line-number evidence | Re-verify after Phase 1 edits (routes/workspace.php +24 lines, Workspace.php +21) |

## 6. Findings that matter for the target design

1. **External users must not enter staff-oriented features.** The kit uses `workspace_user` for shared membership. Owner/client identities must not be added to that staff membership by default or they could appear in member lists, chat pickers, dashboard counts and branch staff assignments. Target design must separate profile ownership from staff membership (ADR-003, BR-06).
2. **`Gate::before` super-admin bypass** makes `is_super_admin` ignore every future policy. Reserve it for the platform operator/developer; do not use it for the company's System Administrator (ADR-004).
3. **Equipment** is a demo, not a property model (all baseline docs agree). Disable or remove (UD-18).
4. **Controller-level authorization** is the kit's convention. New modules will use policies (ADR-016).
5. **Locales** en/no exist; no Dhivehi.

## 6. Not implemented or only proposed

The repository has no `account_type` column, OwnerProfile/ClientProfile models, property records, rental applications, viewings, lease versions, charges, payments or payouts. Starter-kit tables must not be treated as evidence that the property-management domain exists.
