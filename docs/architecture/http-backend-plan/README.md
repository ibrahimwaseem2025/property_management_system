# Housing_4_Raajje — Backend HTTP Implementation Blueprint

> **Documentation-only deliverable.** No application code, routes, migrations, seeders or
> frontend files were modified to produce this package. It is the implementation-ready
> plan for the remaining backend HTTP surfaces (W1–W5), written for a future
> implementation agent (e.g. Z.ai) to execute one domain at a time.
>
> This package was produced against the verified repository state on `dev @ f6fdf74`
> ("document update"), with `dev` equal to `origin/dev`. The three reference commits exist
> and are ancestors of `dev`: `3149ca8`, `a4234f3`, `e2ad98f`.

---

## 1. Repository baseline verification

| Check | Result |
|---|---|
| Current branch | `dev` |
| Working tree | clean before this deliverable (`git status --short` empty); after creating this package the only change is the untracked `docs/architecture/http-backend-plan/` directory |
| Local `dev` vs `origin/dev` | identical (`0 0`; HEAD `f6fdf74`, origin/dev `f6fdf74`) |
| Commit `3149ca8` | exists; ancestor of `dev` ("del phase logs and + architecture files") |
| Commit `a4234f3` | exists; ancestor of `dev` ("Merge phase schema update and completed feature work"; recorded as canonical baseline in the architecture doc) |
| Commit `e2ad98f` | exists; ancestor of `dev` ("H3-1: Listings staff and client HTTP surface") |
| Commits between `3149ca8` and HEAD | `968e1d4` ("complete system architecture"), `f6fdf74` ("document update") |
| `docs/decisions/DECISIONS.md` | **MISSING from the current tree** — deleted in `f6fdf74`. Last copy: `599aef5:docs/decisions/DECISIONS.md` (also at `968e1d4`). Read-only recovery used for this plan. |
| `docs/page_requirements/role_pages/authentication-spec.md` | **MISSING**; only `docs/page_requirements/global/authentication_spec.md` exists (f6fdf74 moved it) |
| `docs/updates/*`, `docs/screenshots/*` | removed in `f6fdf74`; architecture-doc citations to them dangle |
| Authoritative code state | the current tree (`HEAD` / `dev`) |

No source changes were made to the repository while producing this package.

## 2. What this package is

| File | Contents |
|---|---|
| `00-PREREQUISITES-AND-GATES.md` | Module registry facts, exact permissions, `BranchAccess` wiring status, workspace isolation, shared conventions, validation/error contracts, ledger integrity, four-eyes, privacy/anonymisation, external blockers (UD-11), conflicts between page requirements and decisions, per-domain prerequisites |
| `01-ACQUISITION-HTTP.md` | W1 — inquiries, matches/runs, applications; routes, controllers, FormRequests, authorization matrix, response contracts, Pest matrix, dependencies/order, Z.ai brief |
| `02-VIEWINGS-HTTP.md` | W2 — viewings, feedback, owner insights (`OwnerInsightsQuery`); same structure |
| `03-LEASES-HTTP.md` | W3 — leases, parties, documents, signatures/contract generation; same structure |
| `04-FINANCE-HTTP.md` | W4 — schedules, payments, allocations, deposits, fees, payouts, owner statements; same structure |
| `05-MAINTENANCE-HTTP.md` | W5 — requests, updates, costs; same structure |
| `06-PAGE-REQUIREMENT-TRACEABILITY.md` | Every requirement/user story in `docs/page_requirements/**` mapped to role, portal, domain, endpoint group, status (`Implemented` / `HTTP-complete` / `Backend-complete` / `Blocked` / `Descoped`) and blockers; presentational-only list |
| `07-HTTP-CONTRACT-STANDARDS.md` | Shared standards extracted from the Listings reference (`app/Domains/Listings/Http/`, commit `e2ad98f`): routes, controllers, FormRequests, policies, scoping, serialization, error contracts, lifecycle handling, transactions/idempotency, privacy, Pest conventions, readiness gate |

## 3. Verified current state in one paragraph

The platform (auth, workspaces, RBAC, files, chat, notifications, admin) and the housing
foundations (geography, branches, profiles/identity, property registration→approval) are
implemented with HTTP routes and tests. **Listings** gained its HTTP surface in `e2ad98f`
(HTTP-complete, no Vue pages). **Acquisition, Viewings, Leases, Finance and Maintenance
have models, services, policies, migrations and tests (backend-complete) but no
`app/Domains/*/Http`, no routes and no UI.** The `modules` registry already seeds
`acquisition`, `leases`, `finance` and `maintenance`; viewings rides `module:acquisition`.
`BranchAccess` is wired only into Property and Listings; the W1–W5 policies still need it.
`payments` has **no `status` column**. `docs/decisions/DECISIONS.md` is absent from the
tree (recoverable from `599aef5`).

## 4. How to use this package

1. Read `00-PREREQUISITES-AND-GATES.md` and `07-HTTP-CONTRACT-STANDARDS.md` first.
2. Resolve the prerequisite gates for a domain (per `00` §13) — mainly `BranchAccess` wiring
   in that domain's policies and the open decisions listed in the domain document.
3. Hand the **Z.ai Single-Domain Execution Brief** at the end of `NN-<DOMAIN>-HTTP.md` to
   the implementation agent for that one domain only.
4. Do not start frontend/Vue work until the relevant domain is HTTP-complete and its HTTP
   tests pass.

## 5. Recommended W-series implementation order

**First domain to hand to Z.ai: W2 — Viewings** (smallest clean surface) or **W1 —
Acquisition** (largest but the entry point for the client journey). Recommended sequence:

1. **W2 Viewings** — smallest dependency surface; reuses `module:acquisition` gate,
   `ViewingLifecycle`, `OwnerInsightsQuery`; owner insights is the only privacy-critical
   read and has an exact payload test. Prerequisite: `BranchAccess` in `ViewingPolicy`
   (client portal remains blocked on a new identity policy).
2. **W3 Leases** — depends on approved applications (W1) conceptually but its HTTP surface
   can be built against existing services/tests independently; prerequisite `BranchAccess`
   in lease policies + document/signature policies.
3. **W1 Acquisition** — inquiry/application/matchmaker HTTP; prerequisite `BranchAccess`
   in three policies; `PATCH matches/status` stays blocked until a service writer exists.
4. **W5 Maintenance** — prerequisite `BranchAccess` in two policies; verify `reopen` actor
   check; portal visibility payloads.
5. **W4 Finance** — largest authorization/ledger surface; prerequisite `BranchAccess` in
   six policies + reconcile `Payment::scopeVisibleTo` / `OwnerPayout::scopeVisibleTo`;
   payment reversal permission decision required.

## 6. Outstanding blockers (evidence-backed)

- `docs/decisions/DECISIONS.md` missing from the tree (recover from `599aef5`). Not a code
  blocker for W1–W5; a documentation-integrity issue.
- **BranchAccess not wired** into Acquisition, Viewing, Lease, Finance, Maintenance
  policies (`grep -rln BranchAccess app/` → only Property + Listings + the service).
- **`Payment::scopeVisibleTo` / `OwnerPayout::scopeVisibleTo` anomaly:** return zero rows
  for super admins and do not exempt the workspace `Admin` role (unlike `BranchAccess`).
- **Payment reversal permission** is undefined (no policy action; service checks no
  permission). Needs a decision before `POST /finance/payments/{id}/reverse`.
- **`PropertyMatch` follow-up status** has no service writer (no transition map/method;
  `status` not fillable) → `PATCH /matches/{id}/status` blocked.
- **Client viewing portal** has no `viewOwn`/action policy methods → `/my/viewings/*`
  blocked.
- **Maintenance `reopen`** does not assert actor role in the service → portal reopen needs
  a controller-side restriction or service fix decision.
- **UD-11 SMS** blocked (no provider bound) — does not block W1–W5 HTTP; no SMS claim.
- **Page-requirement conflicts/descopes** documented in `00` §12 and `06` §9: payment
  status labels vs no `payments.status`; owner availability toggle; direct messaging vs
  mediated (BR-84); tickets/disputes/amenities/reviews/role-upgrade/owner cost approval/
  contractors descoped; MFA scope U3; client sex U1; phone verification U12.

## 7. Accuracy rules applied

Every class name, method signature, enum value, permission string, migration column, route
and test file cited in this package was read from the repository at `dev @ f6fdf74`.
Where the architecture corpus/decisions disagreed with code, the discrepancy is recorded
in the `Conflicts / Open Decisions` sections (not silently resolved). Items needing a
product/design decision or not evidenced are marked `BLOCKED` or `UNVERIFIED`.
