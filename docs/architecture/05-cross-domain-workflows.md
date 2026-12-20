# 05 — Cross-Domain Workflows

**Purpose:** show how domains cooperate over time, which parts exist in code, and where the chain currently stops.
**Notation:** UML sequence diagrams (Mermaid). Each message names the class or route that performs the action.

---

## 1. Implemented workflow: registration, login and mandatory MFA

**Actors:** Owner or Client (self-registration); any user (login); System Administrator / Branch Manager (MFA policy).
**Status:** Implemented.

```mermaid
sequenceDiagram
    actor U as Visitor / User
    participant R as Register page
    participant CNU as CreateNewUser
    participant DB as Database
    participant WM as WorkspaceMembership
    participant F as Fortify
    participant MFA as EnsureTwoFactorConfirmed

    U->>R: submit names, email, password, account_type
    R->>CNU: create(input)
    CNU->>CNU: validate account_type in owner, client
    CNU->>DB: insert users row
    CNU->>CNU: map account_type to role Owner or Client
    CNU->>WM: attachToDefaultWorkspace(user, role)
    WM->>DB: workspace_user + model_has_roles (team_id)
    CNU->>DB: create empty owner_profiles or client_profiles row
    CNU-->>R: user created
    U->>F: login email + password
    F->>DB: verify credentials, create session
    alt user is admin or branch manager and require_2fa_for_admins is on
        MFA->>U: redirect to /profile until TOTP confirmed
    else otherwise
        F->>U: redirect to /app landing
    end
```

**Evidence:** `app/Domains/Auth/Actions/CreateNewUser.php`, `app/Domains/Workspaces/Support/WorkspaceMembership.php`, `app/Domains/Access/Http/Middleware/EnsureTwoFactorConfirmed.php`, `bootstrap/app.php`, `tests/Feature/Auth/H4rRegistrationTest.php`, `tests/Feature/Auth/MfaEnforcementTest.php`.
**Notes:**
- In multi-tenant `create_own` mode the user gets no workspace at registration; workspace onboarding happens at `/onboarding/workspace`. In the default `join_default` mode the user joins the default workspace.
- Staff accounts are never created through this path.
- If a workspace invitation for the same email exists, email verification is satisfied by the invitation token (`InvitationEmailVerification`).

---

## 2. Implemented workflow: owner property registration to approved property

**Actors:** Owner, Property Specialist or Branch Manager, `BranchResolver`, `ReferenceAllocator`.
**Status:** Implemented (backend and pages). Listing publication after approval is service-only, so the workflow stops at the approved property and seeded/showable listing data.

```mermaid
sequenceDiagram
    actor O as Owner
    actor S as Staff / Manager
    participant PC as PropertyRegistrationController
    participant PL as PropertyLifecycle
    participant BR as BranchResolver
    participant RA as ReferenceAllocator
    participant DB as Database

    O->>PC: POST /property-registrations (draft)
    PC->>DB: insert property_registrations status=draft
    O->>PC: POST /property-registrations/{id}/submit
    PC->>PL: submit
    PL->>DB: check owner profile active + phone_verified_at
    PL->>BR: resolve serving branch from island coverage
    BR-->>PL: branch or candidate list
    PL->>DB: status=submitted, submitted_at, history row
    S->>PC: POST /property-registrations/{id}/review
    PC->>PL: review
    PL->>DB: status=under_review, history row
    alt approved
        S->>PC: POST /property-registrations/{id}/approve
        PC->>PL: approve (single transaction)
        PL->>RA: allocate property code for branch
        RA->>DB: increment workspace_sequences
        PL->>DB: insert properties, first unit A-1, 100 percent ownership
        PL->>DB: stamp approved_property_id, history row
    else rejected or changes requested
        S->>PC: POST reject or request-changes
        PL->>DB: status change + history row with reason
    end
```

**Evidence:** `app/Domains/Property/Http/Controllers/PropertyRegistrationController.php`, `app/Domains/Property/Services/PropertyLifecycle.php`, `BranchResolver.php`, `ReferenceAllocator.php`, `routes/workspace.php`, `docs/phases/phase_03_properties/properties.md` §4.
**Rules enforced:**
- BR-14: owner profile must be active, not soft-deleted, and have `phone_verified_at`.
- BR-20: branch is derived from `branch_service_areas`; staff may override only to a branch that actively covers the island; archived branches refused (BR-07).
- Approval is atomic. A failure rolls back the property, unit, ownership, stamp and history.

---

## 3. Implemented workflow: profile verification and sensitive-data reveal

**Actors:** Branch Manager / Admin (verify, reveal), Staff / Receptionist (view basic), Owner / Client (self).
**Status:** Implemented.

```mermaid
sequenceDiagram
    actor M as Admin or Branch Manager
    participant OC as OwnerProfileController
    participant PL as ProfileLifecycle
    participant IV as IdentityVault
    participant DB as Database
    participant LOG as Activity log

    M->>OC: POST /owners/{id}/verify
    OC->>PL: verifyOwner(profile, actor)
    PL->>DB: status=active, verified_by, verified_at, phone_verified_at
    M->>OC: GET /owners/{id}
    alt actor holds view owner sensitive data or is the owner
        OC->>IV: decrypt identity number for dedicated sensitive payload
        OC->>LOG: write sensitive_access entry (actor, subject, fields, no values)
        OC-->>M: basic payload + sensitive payload
    else actor holds only view owner profiles
        OC-->>M: basic payload, no identity or bank values
    end
```

**Evidence:** `app/Domains/Profiles/Services/ProfileLifecycle.php`, `IdentityVault.php`, `OwnerProfileController.php`, `ClientProfileController.php`, `docs/phases/phase_02_profiles/profiles.md` §2.2–§2.4.

---

## 4. Partially implemented workflow: listing publication and client search

**Actors:** Branch Manager (publish), Staff (prepare), Client (search).
**Status:** Partially implemented. `ListingLifecycle`, `scopeSearchable`, policy and tests exist. There is no route, controller or page, so the sequence below is reached only through service calls in tests and seeders (`R3-D2`).

```mermaid
sequenceDiagram
    actor BM as Branch Manager
    participant LC as ListingLifecycle
    participant DB as Database
    participant L as PropertyListing
    actor C as Client

    BM->>LC: publish(listing, actor)
    LC->>LC: assertPublishable inside transaction
    LC->>DB: check property active, unit active, ownership current, owner active
    LC->>DB: publication_status=published, published_at, approved_by
    LC->>DB: append listing_status_history row
    C->>L: scopeSearchable
    L->>DB: publication_status=published AND availability_status=available AND not expired
    L-->>C: listings (workspace-scoped)
```

**Evidence:** `app/Domains/Listings/Services/ListingLifecycle.php`, `app/Domains/Listings/Models/PropertyListing.php`, `docs/phases/phase_04_listings/listings.md` §5, §7.
**Current limits:**
- No HTTP endpoint or Vue page.
- Owner availability toggles do not exist.
- `availability_status` cannot be changed by any R3 code path; `reserved` is assigned by the planned R4 service; `rented`/`available` by the planned R6 lease service.

---

## 5. Planned end-to-end rental lifecycle (R4–R8)

**Purpose:** show the target business chain the assignment describes. Every step below was **Planned** at audit time (approved design: `docs/database_schema/SCHEMA-RECONCILIATION.md` §4); the R1–R9 phases have since implemented it — see `docs/phases/*/PHASE-LOG.md`.

```mermaid
sequenceDiagram
    actor C as Client
    actor RC as Receptionist
    actor S as Staff
    actor BM as Branch Manager
    participant ACQ as Acquisition domain
    participant VIEW as Viewings domain
    participant LEASE as Leases domain
    participant FIN as Finance domain
    participant MAINT as Maintenance domain

    C->>ACQ: browse published available listings, submit inquiry
    ACQ->>ACQ: inquiry lifecycle + history (R4)
    RC->>ACQ: capture walk-in inquiry, route to branch staff
    S->>ACQ: run matching from client preferences (never sex or date of birth)
    ACQ->>ACQ: write match_run + property_matches
    C->>ACQ: submit rental application, status history
    S->>VIEW: schedule viewing with staff escort
    VIEW->>VIEW: confirm or reschedule, complete with staff id and date
    S->>VIEW: record standardised feedback categories + owner summary
    ACQ->>ACQ: review application, approve, reserve listing (BR-33 cap)
    BM->>LEASE: prepare lease with terms, versioned contract, executing staff id
    C->>LEASE: sign contract, LEASE->>LEASE: record signature on final version
    BM->>LEASE: approve lease, LEASE->>LEASE: both signatures verified
    LEASE->>FIN: activation transaction: deposit, advance and rent schedules
    LEASE->>ACQ: listing availability becomes rented
    C->>FIN: pay rent, FIN->>FIN: append payment + allocate to schedule
    FIN->>FIN: calculate management fee from active agreement, calculate payout
    C->>MAINT: report maintenance request
    MAINT->>MAINT: triage, assign, update with visibility flags, record cost
    MAINT->>MAINT: delivery logger records SMS/email alert attempts (FR-2)
```

**Planned rules from the roadmap and reconciliation:**
- Matching reads client preferences only; BR-15 forbids sex and date of birth as criteria.
- One open application per client per unit (BR-33, partial unique); one live lease per unit (BR-54, partial unique).
- Lease activation is one transaction: lease active, listing rented, deposit row, schedules created.
- Payments are append-only ledger rows; allocations capped on both sides; deposit movements append-only.
- Fees come from the active management agreement (`property_management_agreements.fee_type`, `fee_value`); no universal rate.
- Maintenance updates have separate owner-visible and client-visible flags; mediated chat replaces direct owner–client threads.
- FR-1 fields on leases: `executing_staff_user_id`, execution date and fixed duration.
- FR-2: `notification_delivery_logs` records delivery attempts for renewal, rent and maintenance alerts.

**Evidence for planning:** the approved design — `docs/database_schema/SCHEMA-RECONCILIATION.md` §4.D–§4.I; `docs/database_schema/FINAL-INTEGRATED-SCHEMA.md`; implementation record in `docs/phases/*/PHASE-LOG.md`.

---

## 6. Cross-domain boundary today

| From domain | To domain | Coupling that exists now | Status |
|---|---|---|---|
| Auth | Workspaces | `CreateNewUser` attaches membership and role | Implemented |
| Auth | Profiles | Creates empty owner/client profile on registration | Implemented |
| Profiles | Property | BR-14 owner verification gate; property ownership references owner profile | Implemented |
| Organisation | Property | `BranchResolver` derives branch from service areas | Implemented |
| Property | Listings | Publish gate checks property, ownership, unit, owner | Implemented (service) |
| Profiles | Listings | Owner active check; `ListingPolicy::viewOwn` via ownership | Implemented (service/policy) |
| Property | Files | `FileOwner` contract on property and property registration; gallery metadata over `file_items` | Implemented |
| Listings | Projected R4/R6 | Availability `reserved`/`rented` writers | Planned |
| Any domain | Notifications | Generic email/in-app notifications exist, but no lease/rent/maintenance events | Planned |
| Any domain | Chat | Generic conversations only; mediated context threads | Planned |
| All domains | Activity log and live broadcast | `LogsActivity` and `ResourceChanged` pattern | Implemented |

---

## 7. Failure and boundary behaviour observed in code

- Illegal lifecycle transitions raise domain exceptions mapped to 422 responses: `InvalidRegistrationTransition`, `InvalidListingTransition`, `InvalidProfileTransition`.
- Reference allocation retries on unique violation (`ReferenceAllocator::MAX_ATTEMPTS = 5`) and joins the caller's transaction.
- Cross-workspace access is denied by the `BelongsToWorkspace` scope and controller `assertBelongs` checks; composite foreign keys prevent cross-workspace references at database level.
- Identity encryption uses a dedicated key in production; non-production derives keys from `APP_KEY` (recorded deviation R1-D1). Ciphertext and HMAC are hidden from serialization and logs.
- Soft-deleted profiles lose self-service reads (for example `ListingPolicy::viewOwn`).
