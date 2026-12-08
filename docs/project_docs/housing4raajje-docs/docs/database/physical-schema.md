# Physical Relational Schema

Meets assignment §4C (tables, PKs, FKs, relationships). Column types and allowed values: `data-dictionary.md`. Visual views: `domain-model.md` (DB-02a/b/c).
**Status:** `[PHASE-1]` for `branches`, `branch_user`; everything else `[TARGET]`.

## 1. Relational schema (notation: `table(PK; FK→target; UK…)`)

```
users(id; …)                                                  [EXISTING]
workspaces(id; …)                                             [EXISTING]
branches(id; workspace_id→workspaces; manager_id→users; UK(workspace_id,slug), UK(workspace_id,name), UK(workspace_id,code))   [PHASE-1]
branch_user(PK(branch_id,user_id); branch_id→branches; user_id→users)                                                          [PHASE-1]

districts(id; workspace_id→workspaces; branch_id→branches; UK(workspace_id,name))
owner_profiles(id; workspace_id→workspaces; user_id→users UK; branch_id→branches; verified_by_user_id→users; UK(workspace_id,id_number_hash))
client_profiles(id; workspace_id→workspaces; user_id→users UK; branch_id→branches; managed_by_user_id→users; verified_by_user_id→users; UK(workspace_id,id_number_hash))
client_preferred_districts(PK(client_profile_id,district_id); client_profile_id→client_profiles; district_id→districts)

properties(id; workspace_id→workspaces; owner_profile_id→owner_profiles; branch_id→branches; district_id→districts; created_by_user_id→users; assigned_specialist_id→users; UK(workspace_id,reference))
property_reviews(id; property_id→properties; reviewer_user_id→users)

feedback_reasons(id; workspace_id→workspaces; UK(workspace_id,code))
viewings(id; workspace_id→workspaces; branch_id→branches; property_id→properties; client_profile_id→client_profiles; application_id→rental_applications; requested_by_user_id→users; scheduled_by_user_id→users; escort_staff_id→users)
viewing_feedback(id; viewing_id→viewings UK; recorded_by_user_id→users)
viewing_feedback_reasons(PK(viewing_feedback_id,feedback_reason_id); viewing_feedback_id→viewing_feedback; feedback_reason_id→feedback_reasons)

rental_applications(id; workspace_id→workspaces; branch_id→branches; property_id→properties; client_profile_id→client_profiles; reviewed_by_user_id→users)
property_matches(id; workspace_id→workspaces; branch_id→branches; property_id→properties; client_profile_id→client_profiles; actioned_by_user_id→users; UK(property_id,client_profile_id))

leases(id; workspace_id→workspaces; branch_id→branches; property_id→properties; owner_profile_id→owner_profiles; client_profile_id→client_profiles; application_id→rental_applications UK; created_by_user_id→users; approved_by_user_id→users; renewed_from_lease_id→leases; UK(workspace_id,lease_number))
lease_versions(id; lease_id→leases; version_number; lease_reference; terms_snapshot; contract_file_item_id→file_items; document_hash; created_by_user_id→users; UK(lease_id,version_number))
lease_signatures(id; lease_version_id→lease_versions; signer_user_id→users; signature_file_item_id→file_items; UK(lease_version_id,signer_role))
lease_charges(id; workspace_id→workspaces; lease_id→leases; UK(lease_id,type,period_start))
payments(id; workspace_id→workspaces; branch_id→branches; lease_id→leases; charge_id→lease_charges; recorded_by_user_id→users; reverses_payment_id→payments; proof_file_item_id→file_items; UK(workspace_id,receipt_number))
owner_payouts(id; workspace_id→workspaces; branch_id→branches; owner_profile_id→owner_profiles; property_id→properties; lease_id→leases; approved_by_user_id→users; statement_file_item_id→file_items; UK(lease_id,period_month))

maintenance_requests(id; workspace_id→workspaces; branch_id→branches; property_id→properties; lease_id→leases; reported_by_user_id→users; assigned_to_user_id→users)
maintenance_updates(id; maintenance_request_id→maintenance_requests; author_user_id→users)
inquiries(id; workspace_id→workspaces; branch_id→branches; assigned_to_user_id→users; created_by_user_id→users; client_profile_id→client_profiles; property_id→properties)

conversations(… ; branch_id→branches)                          [EXISTING + 4 columns]
```

## 2. Referential integrity rules

Principle: **business history is never cascaded away.** CASCADE only for pure child rows owned by their parent; RESTRICT for anything that evidences a transaction.

| FK | On delete | Reason |
|---|---|---|
| any `workspace_id` | CASCADE | Kit convention (workspace removal) |
| `branches.manager_id`, `*.assigned_*`, `*.reviewed_by`, `*.verified_by`, `*.managed_by` → users | SET NULL | Staff may leave; history rows stay |
| `*_by_user_id` that evidences an action (created_by, recorded_by, reviewer, author, signer) | RESTRICT | Never lose who did it; users are soft-deleted/banned, not removed |
| `districts.branch_id` | RESTRICT | Branch with districts cannot be deleted; archive instead |
| `properties.*` (owner_profile, branch, district) | RESTRICT | |
| `rental_applications`, `viewings`, `leases`, `lease_versions`, `lease_signatures`, `lease_charges`, `payments`, `owner_payouts`, `maintenance_requests` → property/lease/profile/version | RESTRICT | Financial/legal/application history |
| `viewing_feedback.viewing_id`, `viewing_feedback_reasons`, `property_reviews.property_id`, `maintenance_updates.request_id`, `client_preferred_districts`, `property_matches.*` | CASCADE | Pure children |
| `*_file_item_id` → file_items | SET NULL | Losing a file must not delete the record |
| `branch_user` | CASCADE | Phase 1 |

**Hard-delete policy:** `branches` hard-delete exists in Phase 1 (cascades pivot). Once `districts` or `properties` reference a branch, RESTRICT blocks it, which is the intended behaviour: the UI should then say "archive instead".

## 3. Unique constraints and indexes (new, beyond §1 keys)

| Table | Index | Purpose |
|---|---|---|
| properties | `(workspace_id, branch_id, verification_status, availability_status)` | Verification queue, branch lists |
| properties | `(district_id, monthly_rent)` | Search |
| properties | `(owner_profile_id)` | Owner dashboard |
| viewings | `(branch_id, status, scheduled_at)`, `(property_id, status)`, `(escort_staff_id, scheduled_at)` | Calendars, counters, double-booking check |
| rental_applications | `(branch_id, status)`, `(client_profile_id, status)` | Queues, "my applications" |
| leases | `(branch_id, status, end_date)` | Renewal scan |
| lease_charges | `(due_date, voided_at)`, `(lease_id, due_date)` | Overdue scan, ledger; paid status is derived |
| payments | `(lease_id, paid_on)`, `(branch_id, paid_on)` | Statements, reports |
| owner_payouts | `(owner_profile_id, period_month)` | Earnings dashboard |
| maintenance_requests | `(branch_id, status, priority)`, `(property_id)` | Triage board |
| conversations | `(context_type, context_id)` | Context threads |

## 4. Partial unique indexes (business invariants)

| Invariant | Definition | Rule |
|---|---|---|
| One open application per client per property | `UNIQUE (client_profile_id, property_id) WHERE status IN ('submitted','under_review','approved')` | BR-33 |
| One live lease per property | `UNIQUE (property_id) WHERE status IN ('awaiting_signatures','active')` | BR-54 |

PostgreSQL documents unique partial indexes as enforcing uniqueness only over rows matching the predicate (R-09). **Verify** support and migration syntax on both the production engine and the SQLite test engine; always keep the same check in the service layer too, so a violation produces a friendly validation message rather than a `QueryException` (this is the Phase 1 slug-race lesson).

## 5. CHECK constraints and enumerations

Enumerations listed in the data dictionary are PHP backed enums, one class per column, shared by validation, factories and policies. Add DB CHECKs where both engines support them: positive money, `end_date >= start_date`, `rooms` range, percentage 0–100. Where the engine cannot, validate in `FormRequest` + service and cover with tests.

## 6. Workspace and branch data-isolation strategy

| Layer | Mechanism | Protects against |
|---|---|---|
| 1 Workspace | `ResolveWorkspace` + `BelongsToWorkspace` global scope `[EXISTING]` | Cross-tenant leakage |
| 2 Account classification | Staff route: workspace membership + team role; portal route: OwnerProfile/ClientProfile ownership | Owners/clients reaching staff screens |
| 3 Branch | `BranchAccess::branchIdsFor($user)` + per-model `scopeVisibleTo($query, $user)` + policy `view/update` | Staff of branch A reading branch B |
| 4 Ownership | Owner/client policies compare `profile.user_id = auth id` through the relation | IDOR across owners/clients (R-03, R-05) |
| 5 Field level | Resource classes/props whitelist per role; encrypted + masked sensitive fields | Over-exposure inside an allowed record |
| 6 Database | FKs, RESTRICT, partial uniques, CHECKs | Corruption when app logic is bypassed |
| 7 Tests | Isolation test suite per module, per role pair | Regressions (OWASP: verify, don't assume) |

**Why not a global branch scope:** Admin and multi-branch staff legitimately span branches, and a global scope silently hides rows and complicates reporting. Explicit `visibleTo` keeps intent visible in code review.
**Optional hardening, not planned:** PostgreSQL Row-Level Security (R-03); would need a non-bypass DB role.

## 7. Migration plan (order and compatibility with Phase 1)

1. No global `account_type` migration until the owner/client account model is approved.
2. `add_code_to_branches` only if the optional display code is approved.
3. `create_districts_table` + seeder (data supplied by the business; **placeholder list must be confirmed**).
4. `create_owner_profiles_table`, `create_client_profiles_table`, `create_client_preferred_districts_table`.
5. `create_properties_table`, `create_property_reviews_table`.
6. `create_feedback_reasons_table` + seeder.
7. `create_rental_applications_table`, `create_property_matches_table`.
8. `create_viewings_table`, `create_viewing_feedback_table`, `create_viewing_feedback_reasons_table` (after rental applications because `viewings.application_id` FK is optional).
9. `create_leases_table`, `create_lease_versions_table`, `create_lease_signatures_table`.
10. `create_lease_charges_table`, `create_payments_table`, `create_owner_payouts_table`.
11. `create_maintenance_requests_table`, `create_maintenance_updates_table`.
12. `add_context_to_conversations`.
13. `create_inquiries_table`.

Rules for every migration: additive only; no edits to Phase 1 migrations; each has a down(); factories + seeders + `migrate:fresh` check; modules registered (`modules` row, morph alias, capabilities `files`/`log`) like `branch`.

## 8. Validation against the Phase 1 schema

| Check | Result |
|---|---|
| New tables referencing `branches` use the Phase 1 PK (bigint) | Consistent |
| `branch_user` remains the only staff↔branch relation | Yes; no duplicate table |
| `branches.manager_id` remains the only manager source | Yes (ADR-005) |
| Phase 1 `branches` columns need no change except optional `code` | Yes |
| `districts.branch_id RESTRICT` interacts with Phase 1 hard delete | Intentional: forces archiving |
