# 03 — LEASES HTTP (W3)

> Scope: `leases`, `lease_parties`, `lease_documents`, `lease_signatures`,
> `lease_status_history`, `ContractGenerator`, `SignatureService`.
> **No `app/Domains/Leases/Http/` directory or lease route exists today.**
> Every route in §B is `PROPOSED`.
> Module gate: `module:leases` (module row seeded by `ModuleSeeder.php`).

---

## A. Existing implementation inventory

### Models
| File | Notes |
|---|---|
| `app/Domains/Leases/Models/Lease.php` | `leases`; implements `FileOwner` (contract tree via `HasFiles` used? — verified `FileOwner`; `canManageFiles`/`canViewFiles`). Fillable: `workspace_id, lease_reference, application_id, property_id, property_unit_id, owner_profile_id, client_profile_id, branch_id, executing_staff_user_id, renewed_from_lease_id, start_date, end_date, duration_months, monthly_rent, advance_amount, security_deposit_amount, currency_code, payment_frequency, council_registration_ref, council_registered_on, generated_at`. `status` and stamps (`approved_by_user_id`, `approved_at`, `fully_signed_at`, `activated_at`, `terminated_at`, `termination_reason`, `renewal_reminder_sent_at`) are **not** mass-assignable. Relations: `application`, `property`, `unit`, `ownerProfile`, `clientProfile`, `branch`, `executingStaff`, `approver`, `renewedFrom`, `successor`, `parties`, `documents`, `schedules`, `payments`, `securityDeposit`, `fees`, `payouts`, `signatures`, `statusHistory`, `listing()` (via application? — verify: method exists returning `?PropertyListing`), scopes `live`, `status`; `isLive()`; `canTransitionTo`/`assertTransitionTo`. |
| `app/Domains/Leases/Models/LeaseParty.php` | `lease_parties`; fillable: `workspace_id, lease_id, owner_profile_id, client_profile_id, party_role`. `assertExactlyOneProfile()` (CHECK + model); `scopeRole`. |
| `app/Domains/Leases/Models/LeaseDocument.php` | `lease_documents`; fillable: `workspace_id, lease_id, document_version, document_type, terms_snapshot, file_item_id, document_hash, is_final, generated_at, created_by_user_id`. Casts: `document_type` → `LeaseDocumentType`, `terms_snapshot` array, `is_final` bool. Relations: `lease`, `fileItem`, `creator`, `signatures`. `verifyIntegrity(?string $expectedHash = null): bool`. |
| `app/Domains/Leases/Models/LeaseSignature.php` | `lease_signatures`; fillable: `workspace_id, lease_id, lease_document_id, signer_user_id, owner_profile_id, client_profile_id, signer_role, signature_reference` (remaining columns — method/status/signed_at/typed_name etc. — are written by `SignatureService` via `forceFill`). Casts: `signature_method` → `LeaseSignatureMethod`, `status` → `LeaseSignatureStatus`, `signed_at` datetime. Relations: `lease`, `document`, `signer`, `ownerProfile`, `clientProfile`, `signatureFileItem`; `scopeRole`. Unique `(lease_document_id, signer_role)`; `document_hash_at_signing`. |
| `app/Domains/Leases/Models/LeaseStatusHistory.php` | append-only (`UPDATED_AT = null`); `scopeChronological`. |

### Services and exact signatures
| File | Methods |
|---|---|
| `app/Domains/Leases/Services/LeaseLifecycle.php` | `draftFromApplication(RentalApplication $application, User $executingStaff, array $terms): Lease` — `$terms` keys: `startDate`, `durationMonths`, `monthlyRent`, `advanceAmount`, `securityDepositAmount`, `paymentFrequency`, `councilRegistrationRef`, `parties` (each `role` in `LeasePartyRole`, and `owner_profile_id`/`ownerProfile` or `client_profile_id`/`clientProfile` — exactly one). `draftRenewal(Lease $predecessor, User $executingStaff, array $terms): Lease` (same keys; defaults from predecessor). `approve(Lease $lease, User $manager): void` (BR-52: only `draft`; refuses self-approval when `executing_staff_user_id === manager->id`). `sendForSignatures(Lease $lease, User $actor): void` (requires approval stamp; generates v1 + signature placeholders; BR-54 live-lease check). `reviseTerms(Lease $lease, User $actor, array $terms): void` (keys `monthlyRent`, `advanceAmount`, `securityDepositAmount`, `durationMonths`, `startDate`; BR-55 version bump voids pending signatures). `generateContract(Lease $lease, User $actor): LeaseDocument`. `activate(Lease $lease, User $actor): void` (gate: `fully_signed_at !== null`, transition legal; atomic: listing `rented`, application `converted_to_lease`/others rejected, deposit container, schedules). `terminate(Lease $lease, User $manager, string $reason): void`. `cancel(Lease $lease, User $actor, string $reason): void`. `expire(Lease $lease, ?User $actor = null): void`. `flagRenewalReminder(Lease $lease, Carbon $asOf): bool`. `computeEndDate(Carbon $start, int $months): Carbon`. |
| `app/Domains/Leases/Services/ContractGenerator.php` | `generate(Lease $lease, User $actor, array $termOverrides = []): LeaseDocument` (creates file item + PDF via `ContractPdfEngine`, SHA-256 `document_hash`, `terms_snapshot`, `document_version` sequential, calls `SignatureService::createPlaceholders`). |
| `app/Domains/Leases/Services/SignatureService.php` | `createPlaceholders(Lease $lease, LeaseDocument $document): void` (one pending row per role owner/client); `sign(LeaseSignature $signature, User $signer, array $payload): LeaseSignature` — payload keys: `method` (`typed_name`\|`drawn`), `typedName` (required for typed), `drawnPng` (required for drawn, base64), `ipAddress`, `userAgent`, `consentTextVersion`; `decline(LeaseSignature $signature, User $signer, string $reason): LeaseSignature`; `voidSuperseded(Lease $lease): int`. Signing checks: row status pending, lease in `awaiting_signatures|partially_signed`, signer is the row's `signer_user_id` and matches the party behind the role, document hash matches (tamper guard), stamps `fully_signed_at` when both roles signed the same final version. |
| `app/Domains/Leases/Services/{LocalContractPdfEngine,GotenbergContractPdfEngine}.php` | implement `Contracts/ContractPdfEngine::render(string $html, string $title): string`; bound in `AppServiceProvider` (Local in local/testing, Gotenberg otherwise). |
| `Contracts/ContractPdfEngine.php` | interface. |

### Enums
- `Enums/LeaseStatus.php`: `draft, awaiting_signatures, partially_signed, active, expiring, expired, terminated, cancelled`; `live()` = `awaiting_signatures, partially_signed, active`; `transitions()` — `draft → awaiting_signatures|cancelled`; `awaiting_signatures → draft|partially_signed|cancelled`; `partially_signed → draft|active|cancelled`; `active → expired|terminated|expiring`; `expiring → expired|terminated`; terminal: `expired, terminated, cancelled`.
- `Enums/LeaseDocumentType.php`: `contract, annexure`.
- `Enums/LeasePartyRole.php`: `co_tenant, guarantor, co_owner`.
- `Enums/LeaseSignatureMethod.php`: `typed_name, drawn`.
- `Enums/LeaseSignatureStatus.php`: `pending, signed, declined, voided`.

### Exceptions
- `Exceptions/InvalidLeaseTransition.php` (`RuntimeException`; `because(string $message): self`).

### Policies (registered in `AppServiceProvider`)
- `Policies/LeasePolicy.php`: `view` (`view leases` or `manage leases` + workspace); `manage` (`manage leases` + workspace); `approve` (`approve leases` + workspace — BR-52/BR-58); `viewOwn` (identity: workspace owner/client profile is the lease's principal pair); `sign` (= `viewOwn`).
- `Policies/LeaseDocumentPolicy.php`: `view` (staff `view/manage leases` or lease party); `manage` (`manage leases` + workspace).
- `Policies/LeaseSignaturePolicy.php`: `view` (staff `view/manage leases` or own row); `sign` (own signature row only — `signer_user_id === user->id` and user is lease party).
- `Policies/Concerns/ResolvesLeaseParty.php` trait (workspace + party check).
- **No `BranchAccess` wiring** in any lease policy (docblocks only).

### Migrations (verified columns)
- `2026_06_13_000000_create_leases_table.php` (columns listed in §A model; includes `approved_by_user_id, approved_at`, `termination_reason`, `renewal_reminder_sent_at`).
- `2026_06_13_000100_create_lease_status_history_table.php`.
- `2026_06_13_000200_create_lease_parties_table.php`: `workspace_id, lease_id, owner_profile_id, client_profile_id, party_role`.
- `2026_06_13_000300_create_lease_documents_table.php`: `workspace_id, lease_id, document_version, document_type, terms_snapshot, file_item_id, document_hash, is_final, generated_at, created_by_user_id`.
- `2026_06_13_000400_create_lease_signatures_table.php`: `workspace_id, lease_id, lease_document_id, signer_user_id, owner_profile_id, client_profile_id, signer_role, signature_method, typed_name, signature_file_item_id, signature_reference, document_hash_at_signing, status, signed_at, ip_address, user_agent, consent_text_version, decline_reason`.
- `2026_06_13_100000_add_lease_settings_to_app_settings_table.php` (`min/max_lease_term_months`; renewal windows per BR-85).

### Existing tests (service/policy level — **no HTTP tests**)
- `tests/Feature/Leases/LeaseLifecycleTest.php` (375), `LeaseDocumentTest.php` (230), `LeaseSignatureTest.php` (286), `LeasesAuthorizationTest.php` (240), `LeasePartyTest.php` (71), `LeasePartialUniqueTest.php` (139), `LeaseSeederTest.php` (120), `RenewalReminderSchedulerTest.php` (104).

### Existing operations vs gaps
**Existing:** full walk draft → approve → send → sign/decline → activate/terminate/cancel/expire; contract generation/versioning/hash; document verification; signature placeholders/signing/declining/voiding; four-eyes approval; BR-54 partial unique; renewal successor; reminders.
**Missing:**
1. HTTP layer (controllers/routes/FormRequests/Inertia pages/tests).
2. `BranchAccess` in `LeasePolicy` staff actions (`view/manage/approve`); branch-scoped index; document/signature staff paths.
3. **Owner/client "request termination / non-renewal"** and **client "request extension/renewal"** have no service or model (renewal is staff-driven `draftRenewal`; termination is manager `terminate`). Those page-requirement actions are **BLOCKED / not designed** — do not invent request tables.
4. No owner-facing tenant-name reveal policy beyond `viewOwn`; owner page wants "tenant anonymized until signed" — the policy currently gives the owner the full lease record. Define the payload redaction rule: before `fully_signed_at`, the owner payload must omit/mask tenant identity fields (proposed shaping rule; verify with product — flag).

---

## B. HTTP route contract

Mounted in `routes/workspace.php` inside `Route::middleware('module:leases')->group(...)`. All PROPOSED.

### Staff + party routes (`Leases\Http\Controllers\LeaseController`, `LeaseDocumentController`, `LeaseSignatureController`)

| Method | URI | Route name | Middleware | Module gate | Role/permission gate | Status |
|---|---|---|---|---|---|---|
| GET | `/leases` | `leases.index` | — | `module:leases` | `view leases` or `manage leases`; branch-scoped index | PROPOSED |
| POST | `/leases` | `leases.store` | `throttle:30,1` | `module:leases` | `manage leases`; drafts from an approved application (BR-50) | PROPOSED |
| GET | `/leases/{lease}` | `leases.show` | — | `module:leases` | staff `view leases` or party `viewOwn` | PROPOSED |
| GET | `/leases/{lease}/history` | `leases.history` | — | `module:leases` | staff `view leases`/`manage leases` or lease party (status history) | PROPOSED |
| POST | `/leases/{lease}/approve` | `leases.approve` | `throttle:30,1` | `module:leases` | `approve leases` + branch; four-eyes in service (BR-52) | PROPOSED |
| POST | `/leases/{lease}/revise` | `leases.revise` | `throttle:30,1` | `module:leases` | `manage leases` + branch (BR-55 version bump when out for signature) | PROPOSED |
| POST | `/leases/{lease}/send-for-signatures` | `leases.send` | `throttle:30,1` | `module:leases` | `manage leases` + branch | PROPOSED |
| POST | `/leases/{lease}/contract` | `leases.contract` | `throttle:30,1` | `module:leases` | `manage leases` + branch (regenerate document version) | PROPOSED |
| POST | `/leases/{lease}/activate` | `leases.activate` | `throttle:30,1` | `module:leases` | `manage leases` + branch; service gate `fully_signed_at` + legal transition | PROPOSED |
| POST | `/leases/{lease}/terminate` | `leases.terminate` | `throttle:30,1` | `module:leases` | `approve leases` + branch (BR-58); `reason` required | PROPOSED |
| POST | `/leases/{lease}/cancel` | `leases.cancel` | `throttle:30,1` | `module:leases` | `manage leases` + branch; `reason` required | PROPOSED |
| POST | `/leases/{lease}/renew` | `leases.renew` | `throttle:30,1` | `module:leases` | `manage leases` + branch; `draftRenewal` | PROPOSED |
| GET | `/leases/{lease}/documents/{leaseDocument}` | `leases.documents.show` | — | `module:leases` | `LeaseDocumentPolicy::view` (staff or party) | PROPOSED |
| GET | `/leases/{lease}/documents/{leaseDocument}/download` | `leases.documents.download` | — | `module:leases` | `LeaseDocumentPolicy::view`; file download via the document's `FileItem` (policy-checked) | PROPOSED |
| POST | `/leases/{lease}/documents/{leaseDocument}/signatures/{leaseSignature}/sign` | `leases.signatures.sign` | `throttle:30,1` | `module:leases` | `LeaseSignaturePolicy::sign` (own row only — owner or client party) | PROPOSED |
| POST | `/leases/{lease}/documents/{leaseDocument}/signatures/{leaseSignature}/decline` | `leases.signatures.decline` | `throttle:30,1` | `module:leases` | `LeaseSignaturePolicy::sign` (own row only) | PROPOSED |

Signing/decline are placed in the same group but are identity-gated by the signature policy — staff cannot sign on a party's behalf (service re-asserts `signer_user_id === actor->id`).

### Portal (owner + client) routes — same officer lane uses `viewOwn`

| Method | URI | Route name | Middleware | Module gate | Role/permission gate | Status |
|---|---|---|---|---|---|---|
| GET | `/my/leases` | `leases.client.index` | — | `module:leases` | Identity: `LeasePolicy::viewOwn` (owner or client party) — 404 for non-party | PROPOSED |
| GET | `/my/leases/{lease}` | `leases.client.show` | — | `module:leases` | `LeasePolicy::viewOwn` | PROPOSED |

Document download and signing use the shared routes above (policies allow the party).

**NOT REQUIRED / BLOCKED:**
- `POST /my/leases/{lease}/request-renewal` and `/request-termination` — no service/model; blocked on product decision.
- Lease PDF "send for signatures" notification endpoints — existing service emits what it emits; no extra HTTP.

---

## C. Controller architecture

| Controller | Responsibility |
|---|---|
| `LeaseController` | Index/show/history; draft from application; approve/revise/send/contract/activate/terminate/cancel/renew actions. |
| `LeaseDocumentController` | Document show + download (authorization via `LeaseDocumentPolicy::view`, file download via the document's `FileItem` with the existing file authorization conventions). |
| `LeaseSignatureController` | Sign/decline own signature row (policy `LeaseSignaturePolicy::sign`); passes `ipAddress`/`userAgent`/`consentTextVersion` + method payload to `SignatureService::sign`/`decline`. |

Rules:
- Every mutation maps `InvalidLeaseTransition` → 422 `ValidationException` (copy `ListingController::runTransition`); service `ValidationException` (term bounds, BR-54 live-lease conflict, BR-56 signature gate, etc.) bubbles as 422.
- `POST /leases` validates `application_id` + terms, resolves the `RentalApplication` in the active workspace, verifies `manage leases` and branch access via the application's branch, and calls `LeaseLifecycle::draftFromApplication($application, $user, $terms)`.
- `POST /leases/{lease}/activate` uses `manage leases`; `terminate` uses `approve leases` (mirror `LeasePolicy::approve` docblock).
- Broadcasts: `broadcastResourceChanged('leases', '<action>', $lease->id, $lease->workspace_id)` after every mutation that changes list-visible state; `sign`/`decline` broadcast as update.
- Nested route binding: ensure `{leaseDocument}` belongs to `{lease}` and `{leaseSignature}` belongs to `{leaseDocument}` (controller assert or scoped bindings) — a mismatched id must 404.
- Download: resolve the document's `file_item_id`, authorize via the existing `FileItemPolicy`/owner file conventions and `LeaseDocumentPolicy::view`, then stream using the project's existing download response (do not expose a raw local path publicly).

## D. FormRequest contracts

Location `app/Domains/Leases/Http/Requests/`.

| FormRequest | Fields (bold required) | Rules |
|---|---|---|
| `StoreLeaseRequest` | **`application_id`**, **`start_date`**, **`duration_months`**, `monthly_rent` nullable, `advance_amount` nullable, `security_deposit_amount` nullable, `payment_frequency` nullable string, `council_registration_ref` nullable string, `parties` nullable array of `{party_role in LeasePartyRole, owner_profile_id?|client_profile_id?}` | `application_id` workspace application (service gates status `approved` — BR-50); dates/duration validated by `LeaseLifecycle::assertTermBounds` (settings); amounts numeric ≥ 0 (service/DB); map validated snake_case fields to the service's camelCase `$terms` keys (`startDate`, `durationMonths`, `monthlyRent`, `advanceAmount`, `securityDepositAmount`, `paymentFrequency`, `councilRegistrationRef`, `parties`) in the controller. Party rows: exactly one of owner/client profile id (`LeaseParty::assertExactlyOneProfile`). |
| `ReviseLeaseTermsRequest` | `monthly_rent`, `advance_amount`, `security_deposit_amount`, `duration_months`, `start_date` (all nullable; at least one `required_without_all`) | numeric ≥ 0; service asserts term bounds and bumps version/voids pending signatures (BR-55) |
| `LeaseReasonRequest` (cancel/terminate) | **`reason`** | string max 500 (service rejects empty) |
| `RenewLeaseRequest` | `start_date` nullable, `duration_months` nullable, `monthly_rent` nullable, `advance_amount` nullable, `security_deposit_amount` nullable, `payment_frequency` nullable, `council_registration_ref` nullable | service applies predecessor defaults; term bounds enforced |
| `SignLeaseRequest` | **`method`**, `typed_name` nullable, `drawn_png` nullable, `consent_text_version` nullable | `method` in `LeaseSignatureMethod` values; `typed_name` required_if method `typed_name`; `drawn_png` required_if method `drawn` (base64 PNG); server injects `ipAddress` = `$request->ip()`, `userAgent` = `$request->userAgent()`; map snake_case → service payload keys (`method`, `typedName`, `drawnPng`, `ipAddress`, `userAgent`, `consentTextVersion`) |
| `DeclineSignatureRequest` | **`reason`** | string max 500 |

Business rules in services: application leasable (BR-50), party profiles active, term bounds (BR-53), BR-52 four-eyes, BR-54 one live lease per unit, BR-55 version bump, BR-56 both-signatures-same-final-version activation gate, BR-58 termination, signature identity/hash tamper guard.

## E. Policy and authorization matrix

| Operation | System Admin | Branch Manager | Property Specialist (`Staff`) | Receptionist | Property Owner | Client |
|---|---|---|---|---|---|---|
| Lease list/show/history (staff) | ✅ | ✅ `view leases` | ✅ `view leases` | ✅ `view leases` (read-only) | ⛔ | ⛔ |
| Draft/revise/send/contract/activate/cancel/renew | ✅ | ✅ `manage leases` | ✅ `manage leases` | ⛔ | ⛔ | ⛔ |
| Approve (BR-52) / terminate (BR-58) | ✅ | ✅ `approve leases` | ⛔ (four-eyes gap) | ⛔ | ⛔ | ⛔ |
| Own lease read (`viewOwn`) | — | — | — | — | 🔑 own owner party | 🔑 own client party |
| Document view/download | ✅ | ✅ | ✅ | ✅ (staff) | 🔑 party | 🔑 party |
| Sign / decline own signature row | — | — | — | — | 🔑 own row | 🔑 own row |

Constraints:
- **Branch isolation (prerequisite):** add `BranchAccess::canAccess($user, $lease->branch_id, $workspaceId)` to `LeasePolicy::view/manage/approve`; branch-scoped index; document/signature staff paths branch-check through the lease. Keep `viewOwn`/`sign` identity-only.
- **Workspace isolation:** policy workspace backstop + `ResolvesLeaseParty`; foreign workspace → 404.
- **Four-eyes:** `approve leases` is absent from `Staff`; `LeaseLifecycle::approve` refuses self-approval. Terminate uses the same manager permission. Never bypass.
- **Party self-service:** owner can only view/sign their own lease rows and their own signature row; owner and client cannot sign each other's rows (service enforces).
- **Receptionist:** read-only (`view leases`); no manage/approve.
- **Redaction:** the owner/client payload must not include internal staff identifiers (`executing_staff_user_id`, `approved_by_user_id`), internal branch/IBAN data, or the other party's sensitive data beyond what the lease contract shows. Before `fully_signed_at`, owner-facing tenant identity should be masked/anonymised per owner-dashboard story ("tenant anonymized until signed") — proposed redaction; flag as an open shaping rule (do not invent extra fields).

## F. Request, response and Inertia contracts

| Page | Component | Props |
|---|---|---|
| Lease list (staff) | `Leases/Index` | `leases: {data: LeaseRow[], ...pagination}`, `filters: {status, branch_id, property_id, client_profile_id, q}`, `visible_branches` |
| Lease detail (staff) | `Leases/Show` | `lease: LeaseDetail`, `documents: [DocumentRow]`, `signatures: [SignatureRow]`, `can_approve`, `can_manage` |
| Lease history | `Leases/History` | `lease: {id, lease_reference}`, `history: [{id, old_status, new_status, changed_by_user_id, reason, created_at}]` |
| My leases (portal) | `Leases/ClientIndex` / `ClientShow` | own rows only; redacted per role |

Proposed shapers:
- `LeaseRow`: `id, lease_reference, status, start_date, end_date, duration_months, monthly_rent, advance_amount, security_deposit_amount, currency_code, payment_frequency, generated_at, fully_signed_at, activated_at, branch: {id, name}, property: {id, property_code, name}, unit: {id, unit_code}, owner_profile: {id}, client_profile: {id}`.
- `LeaseDetail`: row + `application: {id, application_reference} | null`, `executing_staff: {id, first_name, last_name}`, `approver: {id, first_name, last_name} | null`, `approved_at`, `council_registration_ref`, `termination_reason`, `renewed_from_lease_id`, `parties: [{id, party_role, owner_profile_id?, client_profile_id?}]`, `status_history`, `documents: [{id, document_version, document_type, document_hash, is_final, generated_at, file_item_id}]`, `signatures: [{id, lease_document_id, signer_role, status, signature_method, typed_name?, signed_at, declined_reason?}]`.
- `DocumentRow`: `id, document_version, document_type, document_hash, is_final, generated_at`.
- `SignatureRow`: `id, lease_id, lease_document_id, signer_role, status, signature_method, typed_name (only staff? — party sees own typed name), signed_at, decline_reason`.
- `LeaseClientRow/Detail`: omit `executing_staff`, `approver`; include only the party's own profile side and the contract facts; mask the other party's identity where the product rule requires.

**Nonexistent fields flagged:** no `leases.termination_requested_at`, no renewal-request columns, no `leases.signed_pdf` (the contract is `lease_documents` + `file_items`), no per-party signature status column on `leases` (it is `lease_signatures` rows / `fully_signed_at`).

## G. Pest v4 feature test matrix

Existing tests (keep): 8 files in §A (56 `it()` cases). **Proposed** `tests/Feature/Leases/LeasesHttpTest.php`:

| Area | Proposed tests |
|---|---|
| Index/show | guest redirect; user without `view leases` → 403; Receptionist/Staff/BM/Admin read; branch-scoped index (UD-01); foreign workspace 404; cross-branch 404 for restricted staff, allowed for Admin/BM; filters status/branch/property/client |
| Draft | draft from approved application creates `draft` lease + history + reference + parties; draft from non-approved application → 422 (BR-50); out-of-bounds terms → 422 (BR-53); missing party profile → 422; cross-workspace application → 404/422 |
| Approval (four-eyes) | Staff (no `approve leases`) denied 404/403; BM/Admin approves draft; self-approval by executing staff → 422; re-approval / non-draft → 422 |
| Send/revise/contract | send before approval → 422; send creates v1 document + two pending signature rows + `awaiting_signatures`; revise on awaiting bumps version, voids pending signatures (BR-55); contract regenerate creates sequential version; BR-54 second live lease on same unit → 422 |
| Signatures | party signs own row (typed + drawn) → `partially_signed`; second party signs same version → `fully_signed_at`; proxy sign (other user) → 422/404; wrong party/role → 422; hash mismatch/tamper → 422; sign without method payload → 422; decline with reason; re-sign signed row → 422; draft/not-awaiting sign → 422 |
| Activation/terminate/cancel/renew | activate before fully signed → 422; activate succeeds atomically (lease active, listing rented, applications converted/rejected, deposit, schedules); repeat activation → 422; terminate requires `approve leases` + reason; Staff denied; cancel with reason; renew creates successor chained `renewed_from_lease_id` |
| Documents | staff/download allowed; owner/client party allowed; non-party 404; foreign workspace 404; document from another lease nested mismatch 404 |
| Portal | own lease list/show via `viewOwn`; other client's lease 404; owner sees own; owner before signature tenant redaction per shaping rule (payload test) |
| Privacy/regression | portal payload excludes staff identifiers; existing 56 tests unchanged; broadcasts dispatched |

## H. Dependencies and implementation order

**Prerequisites:** `00` §13 row W3 — `BranchAccess` in lease policies (staff paths); routes under `module:leases`; `ContractPdfEngine` is bound and faked in tests (already true per AGENTS.md). **Blocked:** owner/client renewal/termination request actions (no model/service).

**Service methods:** §A. **Policies to update:** `LeasePolicy`, `LeaseDocumentPolicy`, `LeaseSignaturePolicy` (staff branch only). **Other domain dependencies:** `Acquisition` (`RentalApplication` approved), `Listings` (listing availability `rented`/`reserved`), `Finance` (`DepositService::ensureForLease`, `ScheduleGenerator::generateOnActivation` called inside `LeaseLifecycle::activate`), `Profiles` (`OwnerProfile`/`ClientProfile` identity), `Files` (`FileItem` for contract/signature documents), `Property` (`ReferenceAllocator`, `SequenceType::Lease`), `Settings` (term bounds). **External blockers:** none (e-signature provider not chosen — typed-name/drawn evidence only; do not promise a qualified e-signature).

**Implementation order:**
1. `BranchAccess` wiring in the three policies + branch-scoped staff index.
2. `LeaseController` read/draft/approve/revise/send/contract/activate/terminate/cancel/renew + routes/requests/tests.
3. `LeaseDocumentController` show/download + nested-binding guards + tests.
4. `LeaseSignatureController` sign/decline + payload mapping + tests.
5. Portal index/show (reuse `viewOwn`) + redaction payload tests.
6. Broadcasts, `pint --dirty`, targeted Pest run.

## I. Z.ai Single-Domain Execution Brief (W3)

```text
You are implementing the W3 LEASES HTTP surface for Housing_4_Raajje (Laravel 13, Pest 4).

Read first:
- docs/architecture/http-backend-plan/00-PREREQUISITES-AND-GATES.md
- docs/architecture/http-backend-plan/07-HTTP-CONTRACT-STANDARDS.md
- docs/architecture/http-backend-plan/03-LEASES-HTTP.md (this plan)
- Reference: app/Domains/Listings/Http/Controllers/ListingController.php,
  app/Domains/Listings/Policies/ListingPolicy.php, routes/workspace.php,
  tests/Feature/Listings/ListingHttpTest.php

Scope — implement ONLY the Leases HTTP layer described in 03-LEASES-HTTP.md:
1. Wire BranchAccess into LeasePolicy (view/manage/approve staff paths),
   LeaseDocumentPolicy view/manage and LeaseSignaturePolicy staff paths; branch-scoped
   index logic. Keep viewOwn/sign identity-based and untouched.
2. Add FormRequests under app/Domains/Leases/Http/Requests/ per §D. Map validated
   snake_case payload fields to the camelCase keys LeaseLifecycle expects.
3. Add LeaseController, LeaseDocumentController and LeaseSignatureController under
   app/Domains/Leases/Http/Controllers/. Reuse LeaseLifecycle, ContractGenerator and
   SignatureService; never write lease/signature status directly. Map
   InvalidLeaseTransition to 422 ValidationException like ListingController::runTransition.
   Dispatch broadcastResourceChanged on mutations.
4. Register the PROPOSED routes in routes/workspace.php inside
   Route::middleware('module:leases')->group(...) with the exact names, methods,
   whereNumber constraints and throttles from §B. Guard nested bindings (document belongs
   to lease, signature belongs to document) with 404. Return the document download through
   the existing FileItem authorization/download conventions.
5. Implement Inertia responses with the component names and prop shapes in §F, using
   explicit shapers. Keep staff-only identifiers out of owner/client payloads; apply the
   documented pre-signature owner redaction rule without inventing new fields.
6. Add Pest v4 HTTP tests (tests/Feature/Leases/LeasesHttpTest.php) covering §G: success
   + DB state/history; validation 422; illegal transitions 422 (never 500); guest;
   missing permission 403/404; foreign workspace 404; cross-branch 404 for restricted
   staff and allowed for unrestricted admin; four-eyes self-approval 422; BR-55 version
   bump; BR-56 activation gate; proxy-sign denial; tamper guard; document authorization;
   privacy payload keys. Keep all existing Leases tests passing.

Constraints:
- Do not add a new module row or permissions. Do not modify frontend files.
- Never invent fields, enums or service methods. If a needed service method is missing,
  stop and report it instead of writing business logic in a controller.
- Run `docker compose exec app vendor/bin/pint --dirty` and
  `docker compose exec app php artisan test tests/Feature/Leases`.

Finish with a report listing files changed/created, routes added, tests run with
pass/fail counts, blocked items (renewal/termination request actions), and confirmation
that no out-of-scope files were modified.
```
