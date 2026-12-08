# Business Rules Catalogue and Unresolved Decisions

Status column: **E** = enforced today (Phase 1 / kit), **P** = proposed (needs build), **U** = depends on an unresolved decision.
Rules are written so they can be turned into tests. "Own branch" means a branch in the user's *branch set* (see `security/authorization.md` §3).

## 1. Rules

### 1.1 Organisation and branches
| ID | Rule | Basis | St |
|---|---|---|---|
| BR-01 | The company is one workspace. Branches are rows in `branches`, never separate workspaces | Brief §2, ADR-001 | E |
| BR-02 | A branch belongs to exactly one workspace and is never global | Phase 1 | E |
| BR-03 | A staff member can be assigned to several branches (`branch_user`) | Assignment staff pool; Phase 1 | E |
| BR-04 | A branch manager must already be assigned staff of that branch; clearing the manager keeps the person as staff | Phase 1 | E |
| BR-05 | A user is "manager of branch B" **iff** `branches.manager_id = user.id`. No second source of truth (no `is_manager` flag on the pivot) | ADR-005 | P |
| BR-06 | Only staff-type accounts may be assigned to branches or named manager | Gap found in review (§design-review) | P |
| BR-07 | Archived (inactive) branches keep history but cannot receive new properties, applications or viewings | Phase 1 archive | P |
| BR-08 | Every branch-owned record carries `branch_id` and must equal its parent property's `branch_id` | NFR-D03 | P |

### 1.2 Accounts and parties
| ID | Rule | Basis | St |
|---|---|---|---|
| BR-10 | Staff accounts are created only by Admin; public registration endpoints create only `owner` or `client` accounts | AR-01 | P |
| BR-11 | Staff/owner/client classification must not rely on a global mutable `users.account_type`. Use workspace membership and team-scoped roles for staff, and workspace-scoped OwnerProfile/ClientProfile records for external users | ADR-003 | P |
| BR-12 | Email verification required before any portal/app access; banned users cannot log in | Kit | E |
| BR-13 | MFA required for all staff accounts; optional for owners/clients | AR-05 | P |
| BR-14 | An owner cannot submit a property until the phone number is verified | AR-08 | P |
| BR-15 | `sex` and `date_of_birth` are collected for the profile only. They must never be used in search ranking, matchmaking, application decisions or reports shown to decision makers | Tenancy anti-discrimination (R-07, bill-stage source) | P |
| BR-16 | National ID/passport uniqueness is enforced across owner_profiles and client_profiles through a workspace-scoped shared identity registry, with normalised document type and blind hash | Data integrity | P |
| BR-17 | A client is matchable only with status `active`, a verified phone and a `max_rent` | AR-19 | P |
| BR-18 | Every owner/client has a registering `branch_id`; visibility rule: staff see a profile if it belongs to their branches **or** it has an application/viewing/lease/property in their branches | Cross-branch reality | P |

### 1.3 Properties
| ID | Rule | Basis | St |
|---|---|---|---|
| BR-20 | Property `branch_id` is derived from `districts.branch_id`; the owner cannot choose a branch | AR-08 | P |
| BR-21 | Only staff of the property's branch (or Admin) may verify it; the reviewer cannot be the same person who created it on the owner's behalf | Four-eyes on data entry | U (UD-12) |
| BR-22 | Rejection and change-request decisions require written notes | AR-17 | P |
| BR-23 | A property is searchable only when `verification_status = approved` AND `availability_status = available` AND owner profile `active` | AR-09,14 | P |
| BR-24 | Owner may set `available` ↔ `under_maintenance` freely. `rented` is set only by the system on lease activation, and cleared on lease end/termination (→ `available`) | AR-09 | U (UD-05) |
| BR-25 | After approval, edits to type, rooms, district or address send the property back to `under_review`; rent changes apply to new leases only and are logged | Integrity | U (UD-15) |
| BR-26 | Changing a property's branch is Admin-only with a reason; open applications/viewings/maintenance are re-pointed in the same transaction | NFR-D03 | P |
| BR-27 | Property records are soft-deleted only; never when a lease exists | History preservation | P |
| BR-28 | The staff who created / verified / is assigned to a property are recorded | AR-33 | P |

### 1.4 Search and applications
| ID | Rule | Basis | St |
|---|---|---|---|
| BR-30 | Search filters: rooms, max rent, district; sorted by recency/price only | AR-14 | P |
| BR-31 | Before an application/viewing exists, clients see district and rent but not house name or exact goalhi; owner contact details are never shown to clients | Prevent bypassing the agency | U (UD-16) |
| BR-32 | A client may hold multiple open applications on different properties, up to a configurable cap | Brief question | U (UD-07) |
| BR-33 | One open application (`submitted`, `under_review`, `approved`) per client per property | NFR-D02 | P |
| BR-34 | Applications are processed by staff of the property's branch regardless of the client's home branch | BR-18 | P |
| BR-35 | Approving an application does not reject the others; when the lease becomes active the remaining open applications on that property become `not_selected` | Avoid premature rejection | P |
| BR-36 | Withdrawal allowed by the client until the lease is `awaiting_signatures` | Fairness | P |

### 1.5 Viewings and feedback
| ID | Rule | Basis | St |
|---|---|---|---|
| BR-40 | A viewing can only be requested/scheduled for an approved, available property | AR-20 | P |
| BR-41 | Scheduled by Receptionist or Specialist of the property's branch; time must be in the future | AR-32 | P |
| BR-42 | The escorting staff must belong to the property's branch and cannot have an overlapping viewing | Operational | P |
| BR-43 | Only `completed` viewings count toward the owner's "total views" | AR-11 | P |
| BR-44 | A viewing cannot be completed without a feedback record (`interested` flag at minimum) | Data quality | P |
| BR-45 | Raw `client_comment` is staff-only. Owners see only `owner_summary` and reason categories, never client identity | AR-12,21 | P |
| BR-46 | Reason percentage = viewings with that reason ÷ completed viewings having feedback; chart shown only when ≥ N responses (setting, proposed N = 3) | Anonymity | U (UD-17) |

### 1.6 Leases
| ID | Rule | Basis | St |
|---|---|---|---|
| BR-50 | A lease is created only from an `approved` application whose property is `available`, owner `active`, client `active` | FR-25 | P |
| BR-51 | `created_by_user_id` (executing staff) and creation date are mandatory and immutable | AR-28 | P |
| BR-52 | Lease approval by the Branch Manager of the property's branch (or Admin); specialist cannot self-approve | FR-26 | U (UD-06) |
| BR-53 | `end_date = start_date + term_months − 1 day`; term bounds are settings (proposed 1–120 months) | AR-24 | P |
| BR-54 | At most one lease per property in `awaiting_signatures` or `active` (partial unique index) | NFR-D02 | P |
| BR-55 | Terms are frozen when the lease reaches `awaiting_signatures`. Any edit creates a new immutable `lease_versions` row, voids existing signatures and returns the lease to `draft` | Integrity of consent | P |
| BR-56 | Lease becomes `active` only when both owner and client have a `signed` signature for the current version | AR-23 | P |
| BR-57 | Activation, in one transaction: set property `rented`, generate charges, mark remaining applications `not_selected`, notify | AR-09,10 | P |
| BR-58 | Early termination needs Branch Manager approval and a reason; frees the property | Governance | P |
| BR-59 | Renewal creates a new lease (`renewed_from_lease_id`); the old lease is never edited | History | P |
| BR-60 | Council registration reference is recorded when required by law | R-07 | U (UD-10) |

### 1.7 Payments and money
| ID | Rule | Basis | St |
|---|---|---|---|
| BR-70 | Charges generated from the lease: security deposit, advance rent, one `monthly_rent` per month of the term | AR-22 | P |
| BR-71 | Payments are append-only. A mistake is fixed by a `reversal` row, never by edit/delete | NFR-D01 | P |
| BR-72 | A receipt cannot exceed the outstanding amount of its charge | Integrity | P |
| BR-73 | Charge status is derived: `paid` when receipts ≥ amount; "overdue" is computed (due date passed and not paid), not stored | Avoid stale data | P |
| BR-74 | The security deposit is a liability to the tenant, not income; refunds require Branch Manager approval and cannot exceed deposit received | R-07 | P |
| BR-75 | Management fee = gross rent received × the lease's snapshot `management_fee_rate`; payouts are monthly, per lease | AR-13 | U (UD-03) |
| BR-76 | Payments are recorded by Specialist or Branch Manager of the property's branch; Receptionist has no financial access | AR-34 spirit | U (UD-12) |
| BR-77 | Owners see only their own earnings; clients only their own charges/payments; staff only their branches' money | AR-10,26 | P |

### 1.8 Maintenance, messaging, notifications, audit
| ID | Rule | Basis | St |
|---|---|---|---|
| BR-80 | A client can raise a request only for a property where they hold an `active` lease; an owner only for their own properties; staff on anyone's behalf | AR-27 | P |
| BR-81 | Maintenance is handled by the property's branch; submission notifies branch staff and the owner | FR-38 | P |
| BR-82 | Updates are `public` (client/owner can read) or `internal` (staff only) | Privacy | P |
| BR-83 | A maintenance request does not change property availability automatically; staff may ask the owner to set `under_maintenance` | AR-09 | P |
| BR-84 | There is no private owner↔client conversation: mediated conversations always include at least one staff participant who can read everything | AR-16 | U (UD-11) |
| BR-85 | Notifications: lease renewal due (default 60 and 30 days before end), payment recorded, maintenance submitted; each reminder sent once (dedupe key) | AR-29 | P |
| BR-86 | State transitions, financial changes and reads of sensitive fields are written to the activity log | NFR-S05 | P |
| BR-87 | Branch reports show only the viewer's branches; Admin sees all | AR-30 | P |

## 2. Question-by-question answers (from your brief)

| Question | Proposed answer | Rule |
|---|---|---|
| Which branch owns a property? | The branch mapped to the property's district | BR-20 |
| How is a property assigned to a branch? | Automatically at submission; Admin can reassign | BR-20, BR-26 |
| Who verifies a property? | Specialist or Manager of that branch | BR-21 |
| Who approves a rental application? | Specialist or Manager of the property's branch | BR-34 |
| Can a client apply to multiple properties? | Yes, with a configurable cap | BR-32 |
| When can a viewing be scheduled? | Approved + available property, future time, free escort | BR-40..42 |
| When can a lease be created? | From an approved application with eligible property/parties | BR-50 |
| How are deposits and payments recorded? | Charges + append-only payments, deposit as liability | BR-70..74 |
| Who sees owner financial info? | Owner; Branch Manager/Specialist of that branch; Admin | BR-77 |
| Which staff access a branch? | Admin all; others via `branch_user` | BR-03, BR-87 |
| Can staff belong to multiple branches? | Yes | BR-03 |

## 3. Unresolved decisions (UD)

"Approval?" = **Y** means it materially changes architecture, security, business rules or assignment scope. Work on unaffected parts continues regardless; where a UD blocks something, the phase plan says so.

| ID | Original requirement | Interpretations | Recommended | Consequence if changed | Approval? |
|---|---|---|---|---|---|
| UD-01 | Branch manager "inherits regional control" (AR-06); Phase 1 gap | (a) manager = data only (b) `is_manager` on pivot + policies (c) `manager_id` + policies | **(c)** Keep `manager_id`; derive authority in policies. Avoids two sources of truth the audit's option (b) would create | Policy and test design; no schema change | **Y** |
| UD-02 | Six roles vs kit's Admin/Editor/User | (a) reuse Editor as Specialist (b) add new roles, retire Editor (c) permissions only | **(b)** Add `branch_manager`, `property_specialist`, `receptionist`, `owner`, `client`; `Admin` = System Administrator; stop granting `manage branches` to Editor | Seeder + migration of existing role assignments | **Y** |
| UD-03 | "Monthly rental yields minus platform management fees" (AR-13): no fee model given | (a) % of rent (b) fixed fee (c) tiered | **(a)** % per lease, default from settings, snapshotted on lease. Cash basis, monthly | `leases.management_fee_rate`, payout calc | **Y** |
| UD-04 | "Client Applications" in verification queue (AR-17) | (a) client registration (b) rental application (c) both | **(c)** Registration checks are a light queue; applications are the main flow | Two queues in UI | N |
| UD-05 | Owner can flag "Rented" (AR-09) | (a) manual toggle (b) system only from lease (c) manual with staff confirmation | **(b)**; owner asks staff for off-platform rentals; staff mark with a reason | Prevents lease/availability contradictions | **Y** |
| UD-06 | Who approves leases? Assignment says specialists "execute" | (a) Specialist alone (b) Manager approval (c) configurable | **(b)** four-eyes on contracts | One extra state and role gate | **Y** |
| UD-07 | Client applies to many properties? | cap vs unlimited | Cap, default 5, setting | Setting only | N |
| UD-08 | Salary oversight (AR-34) | (a) payroll module (b) permission separation only | **(b)** payroll out of scope; document in report | None | **Y** (scope) |
| UD-09 | "Legally binding" digital contract (FR-1) and dual signatures | (a) simple e-signature + audit trail (b) accredited trust-service signature | **(a)** for coursework, with legal check of ETA 2/2022 and excluded matters | Signature table design stays; wording of claims changes | **Y** |
| UD-10 | Council registration of ≥6-month tenancies (bill-stage source) | track ref vs ignore | Track `council_registration_ref` (nullable) after reading the Act | Two nullable columns | N |
| UD-11 | "Mediated by staff supervision" (AR-16) | (a) staff in every thread (b) staff approves each message | **(a)** simpler, still auditable | Chat extension rules | N |
| UD-12 | Receptionist vs financial / reviewer independence | detailed role matrix | As in SEC-01; reviewer ≠ data-entry author | Policy rules | N |
| UD-13 | Currency | MVR only / MVR+USD | MVR only, `currency` column present | Money formatting | N |
| UD-14 | Retention/erasure of personal data | keep indefinitely / policy | Soft-delete profiles; financial & lease records retained; define retention years with the business | Schema unaffected | N |
| UD-15 | Edit approved property | re-review vs free edit | Re-review on structural fields | Workflow state | N |
| UD-16 | What clients see pre-viewing | full address vs district only | District only until viewing scheduled | UI + policy | N |
| UD-17 | Anonymity threshold on owner charts | none / N | N = 3 (setting) | Dashboard logic | N |
| UD-18 | Keep starter "Equipment" demo modules? | keep / hide / remove | Disable in module registry, remove before final submission | Cleaner screenshots & marking | **Y** |
| UD-19 | Is the prototype approved? Does it show these roles/screens? | — | **Unknown. Confirm.** | May require screen changes | **Y** |

## 4. PENDING CONFIRMATION register

The following were named in the assignment review but cannot safely be encoded as constraints or workflows until confirmed.

| ID | Decision required | Current conservative handling | Implementation impact |
|---|---|---|---|
| PC-01 | Minimum registration age and whether 18+ is mandatory | Do not enforce a hard 18+ database rule | Registration validation and profile workflow remain reviewable; no assumed DOB constraint |
| PC-02 | Whether registration branch is selected by the user or assigned by staff | Preserve a nullable/proposed registering branch until the process is approved | Owner/client registration and profile placement remain non-blocking |
| PC-03 | Whether listing view counts mean online views or completed in-person viewings | Count only completed in-person viewings for BR-43; do not report online view counters | Property dashboard metrics remain attributable and not inflated |
| PC-04 | How advance rent is allocated to rental periods | Store the amount on the exact lease version; do not create a period allocation rule yet | Finance migrations and charge generation remain blocked for advance allocation |
| PC-05 | Whether the proposed 10% management fee is approved | No 10% default is hard-coded | Management fee remains nullable at the lease-version level or settings remain unset |
| PC-06 | Whether payroll/staff salary management is in scope | Exclude payroll and salary records | Role separation only; no payroll entity |
| PC-07 | What property details owners/clients see before verification or approval | Show only approved/available search data; withhold exact address and owner phone pending UD-16/BR-31 | Resource and policy field tests; no assumed public listing fields |
| PC-08 | How availability changes during applications, reservations and active leases | Keep verification and availability independent; only lease activation system-sets rented | No automatic status transition is embedded until approval |

Each PENDING CONFIRMATION item must remain visible in the requirements and prototype until it is decided. Marking it resolved requires the approving authority, the chosen value and a source note.
