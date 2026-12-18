# leases.md — Leases and contractual records (Phase R6, HOUSING_4_RAAJJE)

**Status:** implemented (branch `phase05-r4-r6-acquisition-viewings-leases`, test-first checkpoint `1c4eda2`, implementation + docs: this wave)
**Implements:** FINAL-INTEGRATED-SCHEMA §2.7.1–2.7.5 (leases, history, parties, documents, signatures), §11 (the `pending_approval` vocabulary mapping), roadmap §R6 (BR-50/51/52/53/54/55/56/57/58/59/85)
**Companion:** `PHASE-LOG.md` (evidence + deviations R6-D1..D9) · `FINAL-INTEGRATED-SCHEMA.md` §2.7 (approved design)

---

## 1. What this phase built

R6 is the contractual layer over the acquisition funnel: the legally relevant agreement that converts an APPROVED application into an executed lease — with its append-only status history, its additional parties, its versioned contract documents and its dual-signature evidence. The lease is the ONLY writer of the availability axis's `rented` state (and its release back to `available`), completing the R3 write-path lockdown.

| Table | Disposition | Purpose |
|---|---|---|
| `leases` | NEW (W+B, anchor) | The agreement: parties snapshot, terms, BR-52 approval stamp, lifecycle timestamps |
| `lease_status_history` | NEW (W) | Append-only ST-05 walk (composite child FK CASCADE) |
| `lease_parties` | NEW (W) | Additional contractual parties (co-tenants, guarantors, co-owners) beside the principal pair |
| `lease_documents` | NEW (W) | Versioned contract records: terms snapshot + SHA-256 + the kit file |
| `lease_signatures` | NEW (W) | Dual-signature evidence: one row per role per version, hash-stamped at issue |

No staff UI ships in R6 (schema-first policy, R6-D7): the lifecycle is exercised by the tests and the demo seeder; the lease queue/detail/signing surfaces belong to the later dashboard phase.

## 2. Job story

> When an application is approved, the system must let an authorised specialist draft the lease with the agreed terms, require a manager's approval before anything goes out (and refuse self-approval), freeze the exact terms into a versioned hashed contract, collect BOTH the owner's and the client's signatures on the same final version, and — only then — activate the lease in one atomic step: the lease becomes active, the unit's offer becomes rented, the application becomes converted and the losing applications are swept away with a not-selected reason. Terminating, cancelling, expiring and renewing must keep the history intact and never rewrite the past.

## 3. Data dictionary §6 (the lease tables — the leases rewrite)

### 3.1 `leases`
`id` PK · `workspace_id` FK→workspaces CASCADE · `lease_reference` varchar(60) — `UNIQUE(workspace_id, lease_reference)`, allocated from the `lease` workspace sequence (`LSE-ML-00001` style) · `application_id` unsigned bigint NULL — **composite FK (workspace_id, application_id) → rental_applications SET NULL** (provenance; renewals have none) · `property_id` / `property_unit_id` / `owner_profile_id` / `client_profile_id` unsigned bigint — **composite RESTRICT FKs** onto properties/property_units/owner_profiles/client_profiles (the parties snapshot at signing; unit/owner RESTRICT — history must not be deletable from either side) · `branch_id` unsigned bigint — **composite FK → branches RESTRICT** · `executing_staff_user_id` FK→users RESTRICT (BR-51: immutable) · `approved_by_user_id` FK→users SET NULL + `approved_at` (BR-52 — the `pending_approval` vocabulary, R6-D2) · `renewed_from_lease_id` unsigned bigint NULL — **composite self-FK → leases SET NULL** (BR-59 successor chain, never cross-workspace) · `start_date`/`end_date` date (end = start + months − 1 day, month-aligned without overflow; `end_date > start_date` enforced) · `duration_months` smallint unsigned (≥ 1, settings bounds BR-53) · `monthly_rent`/`advance_amount`/`security_deposit_amount` decimal(12,2) · `currency_code` char(3) default `MVR` · `payment_frequency` varchar(20) default `monthly` · `status` varchar(30) default `draft` — enum(`draft|awaiting_signatures|partially_signed|active|expiring|expired|terminated|cancelled`) · `council_registration_ref` varchar(60) NULL · `council_registered_on` date NULL · `generated_at` (first document issued) · `fully_signed_at` (BR-56 gate) · `activated_at` · `terminated_at` + `termination_reason` · `renewal_reminder_sent_at` (BR-85 dedupe stamp) · timestamps. **No soft delete** — terminated/expired/cancelled are the terminal states and the history keeps the walk.

**Keys:** anchor `UNIQUE(workspace_id, id)`; `UNIQUE(workspace_id, lease_reference)`. **Indexes:** (workspace_id, status); (workspace_id, property_unit_id, start_date, end_date) — the BR-54 scan; (workspace_id, client_profile_id); (workspace_id, owner_profile_id).

**Structural rules:** PostgreSQL native CHECKs (`end_date > start_date`, `duration_months >= 1`); SQLite installs the same rules as BEFORE INSERT/UPDATE triggers RAISE(ABORT) — violations throw QueryException on BOTH engines (the R2-D5 trigger pattern). **BR-54 — `leases_one_live_per_unit`:** partial unique index over `property_unit_id` WHERE `status IN ('awaiting_signatures','partially_signed','active')` — identical statement text on both engines; drafts and terminal leases never conflict. The friendly 422 rides on top (`sendForSignatures` pre-checks; the index is the engine backstop).

### 3.2 `lease_status_history`
`id` PK · `workspace_id` FK→workspaces CASCADE · `lease_id` unsigned bigint — **composite FK (workspace_id, lease_id) → leases CASCADE** (the R3-D7 child doctrine) · `old_status` varchar(30) NULL · `new_status` varchar(30) NOT NULL · `changed_by_user_id` FK→users SET NULL (NULL = scheduled system transition) · `reason` text NULL · `created_at` (append-only — no updates). **Keys:** anchor `UNIQUE(workspace_id, id)`. **Index:** (workspace_id, lease_id, created_at). Written exclusively by `LeaseLifecycle`/`SignatureService`; one row per status MOVE — the fully-signed stamp deliberately writes none (R6-D5).

### 3.3 `lease_parties`
`id` PK · `workspace_id` FK→workspaces CASCADE · `lease_id` unsigned bigint — **composite FK → leases RESTRICT** · `owner_profile_id` / `client_profile_id` unsigned bigint NULL — **composite RESTRICT FKs** · `party_role` varchar(30) — enum(`co_tenant|guarantor|co_owner`) · timestamps. **Exactly ONE of the two profile FKs is set** — app guard + engine rule (PostgreSQL CHECK; SQLite triggers), mirroring the lease row's principal pair. Anchor `UNIQUE(workspace_id, id)`; index (workspace_id, lease_id).

### 3.4 `lease_documents`
`id` PK · `workspace_id` FK→workspaces CASCADE · `lease_id` unsigned bigint — **composite FK → leases RESTRICT** · `document_version` smallint unsigned — `UNIQUE(lease_id, document_version)`, sequential from 1 · `document_type` varchar(30) default `contract` — enum(`contract|annexure`) · `terms_snapshot` json NULL — the frozen agreed terms at this version (the audit anchor) · `file_item_id` FK→file_items SET NULL (the PDF bytes ride the kit file system, owner morph `lease`) · `document_hash` char(64) NULL — SHA-256 of the exact rendered bytes · `is_final` boolean default false — set the moment the version is ISSUED for signatures (frozen) · `generated_at` · `created_by_user_id` FK→users RESTRICT · timestamps. **Immutability:** a version that carries a signature (or `is_final`) refuses content rewrites at the model guard (`RuntimeException`); a terms change is always a NEW version (BR-55) that voids the superseded version's signatures.

### 3.5 `lease_signatures`
`id` PK · `workspace_id` FK→workspaces CASCADE · `lease_id` unsigned bigint (denormalised) + `lease_document_id` unsigned bigint — **composite FK → lease_documents RESTRICT** · `signer_user_id` FK→users RESTRICT (the party's identity) · `owner_profile_id`/`client_profile_id` NULL — exactly one, per `signer_role` · `signer_role` varchar(30) — `UNIQUE(lease_document_id, signer_role)` · `signature_method` varchar(30) NULL — enum(`typed_name|drawn`) · `typed_name` varchar(160) NULL / `signature_file_item_id` FK→file_items SET NULL (the drawn PNG, owner morph `lease_signature`) · `signature_reference` varchar(150) NULL — **schema-reserved** (R6-D9) · `document_hash_at_signing` char(64) — stamped at ISSUE, re-checked at signing (the tamper guard) · `status` varchar(20) default `pending` — enum(`pending|signed|declined|voided`) · `signed_at` · `ip_address` varchar(45) · `user_agent` · `consent_text_version` · `decline_reason` · timestamps. **Voiding is a status write** — the rows and their evidence are kept forever (BR-55; consent history).

## 4. The ST-05 lifecycle (as implemented)

```mermaid
stateDiagram-v2
    direction LR
    [*] --> draft : draftFromApplication (BR-50 gates)
    draft --> draft : approve (BR-52 stamp, UD-06 four-eyes)
    draft --> awaiting_signatures : sendForSignatures (freeze, document v1, BR-54 check)
    awaiting_signatures --> partially_signed : first signature
    partially_signed --> partially_signed : second signature (fully_signed_at, BR-56)
    awaiting_signatures --> draft : reviseTerms (BR-55, v_next, signatures voided)
    partially_signed --> draft : reviseTerms (BR-55, v_next, signatures voided)
    awaiting_signatures --> active : activate (atomic, BR-57)
    partially_signed --> active : activate (atomic, BR-57)
    awaiting_signatures --> cancelled : cancel (application swept, reservation released)
    partially_signed --> cancelled : cancel
    draft --> cancelled : cancel
    active --> expiring : scheduler (later workstream)
    expiring --> expired : scheduler
    active --> terminated : terminate (BR-58, manager, reason mandatory)
    expired --> [*]
    terminated --> [*]
    cancelled --> [*]
    active --> active : draftRenewal (BR-59 successor, predecessor untouched)
```

**The vocabulary mapping (§11):** the blueprint's `pending_approval` is the draft row's `approved_by/at` stamp (BR-52) — there is no separate status to migrate. The blueprint's `not_selected` outcome is `rejected` on the application (R4's enum), written exclusively by the lease service's sweep.

**The activation transaction (BR-57, R6-owned writes):** inside ONE database transaction — the single-writer conditional status claim (`awaiting_signatures|partially_signed → active` + `activated_at`), the unit's live offer → `rented` with an availability history row, the lease's application → `converted_to_lease` (through `ApplicationLifecycle::markConverted`), the remaining OPEN applications on the unit → `rejected` with the not-selected reason (BR-35), and the append-only lease history row. Any failure rolls the whole walk back (proven by the sabotage test). The `security_deposits` row and the advance/first-rent schedules are R7's ledger — the documented seam (R6-D1).

**Release writes (R6-exclusive, same discipline):** `terminate`/`expire` flip the offer `rented → available` with history; `cancel` sweeps the application through `markNotSelected` — which releases a still-held reservation (reserved → available) and is a guarded no-op after activation (R6-D6).

## 5. The BR-54 dual-engine pattern

The friendly path (`sendForSignatures`): a live-conflict pre-check throws `ValidationException` on `property_unit_id` — the lease stays draft and nothing is written. The engine backstop: `CREATE UNIQUE INDEX leases_one_live_per_unit ON leases (property_unit_id) WHERE status IN (...)` — the SAME statement text on SQLite and PostgreSQL (no driver branch needed). The raw-insert test proves the index on the test engine; the friendly-422 test proves the lifecycle conversion; both engines accept the identical SQL text.

## 6. The document chain and integrity

1. **Terms snapshot** — the exact agreed terms at this version (reference, dates, rent, advance, deposit, currency, frequency, parties, council ref, clause notes) — frozen into the row.
2. **Contract HTML** — self-contained (no frontend dependency; the print template is a later polish).
3. **PDF engine seam** — `GotenbergContractPdfEngine` (the kit's own converter) in production; `LocalContractPdfEngine` (deterministic, valid PDF 1.4) in local/test — the demo dataset never needs the network (R6-D3). Tests may bind their own fake; a later bind always wins.
4. **Kit file system** — the bytes land in `file_items` owned by the lease (morph `lease`, files capability ON) — previews, quotas and the storage dashboard come free.
5. **Integrity** — the row records SHA-256(bytes); `verifyIntegrity()` re-hashes the stored media and fails closed (missing file/hash → false). Tampered storage does NOT change the recorded hash — the mismatch is detectable.

**Versioning (BR-55):** versions are sequential per lease (`UNIQUE(lease_id, document_version)`); issuing sets `is_final` (frozen); a version with signatures is model-guard immutable; `reviseTerms` applies the term edits to the LEASE row, generates v_next (voiding the superseded version's pending AND signed rows), and returns the lease to `draft` for re-approval (BR-52 re-stamp).

## 7. Signature evidence — and the blueprint caveat

Each version carries exactly one placeholder row per role (`UNIQUE(lease_document_id, signer_role)`), identity-bound to the party's user and stamped with the document hash at issue. `SignatureService::sign` refuses: non-pending rows, leases not out for signatures, proxy signers (the actor must BE the party), and hash mismatches (tamper guard). Typed signatures record the legal name; drawn signatures store the PNG through the kit file system. Every signed row keeps `signed_at`, `ip_address`, `user_agent`, `consent_text_version` — voiding and declining change ONLY the status.

> **Blueprint caveat (carried):** these signatures are system-recorded evidence of intent, not cryptographic digital signatures under a signature law. The evidence set (who, when, from where, on which hash, with which consent text) is designed to be defensible, but the blueprint explicitly allows the pen-and-paper counterpart: the printed contract rides the same file tree, and a scanned copy can join it as a later annexure (`document_type = annexure`). Whether this satisfies the applicable Maldives requirements for tenancy contracts is a business/legal decision outside the system's scope — flag for owner review.

**Self-service authorization:** the owner and the client may read their OWN lease and sign (or decline) ONLY their own role's row of their own lease — identity-based via the workspace-scoped profiles (`LeasePolicy::viewOwn/sign`, `LeaseSignaturePolicy`), never via a permission. Staff read documents/signatures through the lease permissions; staff can never sign on behalf of a party (double-enforced: policy + service guard).

## 8. Renewal (BR-59) and the reminder dedupe (BR-85)

`draftRenewal` requires an ACTIVE predecessor, chains the successor via `renewed_from_lease_id` (defaults: start = predecessor end + 1 day, term/rent/deposit/frequency carried), and never edits the predecessor. The successor walks its OWN lifecycle; BR-54 still forbids two live leases on the unit, so the predecessor must terminate/expire before the successor freezes. `flagRenewalReminder` is DUE when the lease is `active` and the as-of moment sits inside one of the configured windows (`renewal_reminder_days_first` = 60, `renewal_reminder_days_second` = 30 — settings columns, defaults seeded); `renewal_reminder_sent_at` is the dedupe stamp — ONE reminder per lease. The actual notification send is R8's job.

## 9. Authorization matrix

| Capability | Admin | Branch Manager | Staff (Specialist) | Receptionist | Owner | Client |
|---|---|---|---|---|---|---|
| `view leases` | ✓ | ✓ | ✓ | ✓ (calendar hand-offs) | own lease only | own lease only |
| `manage leases` (draft/revise/cancel) | ✓ | ✓ | ✓ | ✗ | ✗ | ✗ |
| `approve leases` (BR-52 / BR-58) | ✓ | ✓ | ✗ (four-eyes) | ✗ | ✗ | ✗ |
| sign own role's row | — | — | ✗ (no proxy) | ✗ | ✓ own lease | ✓ own lease |

The `leases` module row carries `morph_alias = lease` and `capabilities = {files: true, log: true}` — the generated contracts and drawn signature images appear in the lease's own file tree and the module's record counts.

## 10. Seeded dataset (LeaseDemoSeeder)

Prerequisites: the foundation stack through `AcquisitionDemoSeeder` (the under-review Malé application rides R4's slice). The walk: approve the application (reservation) → draft the lease (BR-50 gates re-checked) → manager approval (four-eyes) → freeze (document v1) → dual typed signatures (owner + client, IP/UA/consent stamped) → activate. Verified end state: `LSE-ML-00001` active (activated + fully signed), the unit's offer `rented`, the application `converted_to_lease`, 1 final document, 2 signed signatures on one hash, 4 history rows — and the OTHER Hulhumalé offer keeps its `reserved` state from R3. Idempotent on re-seed; every prerequisite missing → clean skip with a warning, never an exception.

## 11. Blueprint deviation register (for owner review)

See `PHASE-LOG.md` §7 (R6-D1..D9). The material ones for schema review: the `pending_approval` vocabulary rides the draft's approval columns (R6-D2); the activation transaction stops at R7's financial ledger (R6-D1); cancellation keeps signature placeholders pending (R6-D4); the fully-signed stamp writes no history row (R6-D5); `signature_reference` is schema-reserved until the portal surfaces (R6-D9).
