# profiles.md — Identity & portal profiles (Phase R1, HOUSING_4_RAAJJE)

**Status:** implemented (branch `phase02-r1-identity-profiles`, test-first checkpoint `ee67594`, implementation `96b8c0b`, phase log `5cf003e`)
**Implements:** AD-02 (sensitive data), AD-03 (owner/client profile structure), AD-05 (shared identity registry), AD-07 (deletion & history)
**Companion:** `PHASE-LOG.md` (evidence + deviations) · `FINAL-INTEGRATED-SCHEMA.md` §2.1.2, §2.2.x, §9, §13 (approved design)

---

## 1. What this phase built

R1 is the identity layer of the master schema. It replaces the Phase 2 global,
plaintext-profile design with the approved hardened model:

| Table | Disposition | Purpose |
|---|---|---|
| `property_types` | NEW (global) | Vocabulary for registrations (R2) + client preferences |
| `identity_registry` | NEW (W, anchor) | Canonical identity document per workspace; encrypted + blind-indexed |
| `owner_profiles` | REBUILT (W, anchor, soft delete) | Workspace-scoped hardened owner record |
| `client_profiles` | REBUILT (W, anchor, soft delete) | Workspace-scoped hardened client record |
| `client_preferences` | NEW (W, anchor) | Structured matching criteria — the ONLY R4 matching input |
| `client_preferred_islands` / `_local_areas` / `_property_types` | NEW (pivots) | Preferred locations/types on the profile, CASCADE both ways |
| `backfill_profile_workspaces` / `backfill_identity_registry` / `finalize_profiles` / `backfill_client_preferences` | DATA migrations | Precursor M6/M7/M8/M13 rebased onto geography |

## 2. Architecture decisions as implemented

### 2.1 Workspace-scoped profiles (AD-03)

`UNIQUE(workspace_id, user_id)` replaces the global user uniqueness. The same
person may hold an owner profile in every workspace where they hold the Owner
role — the workspace-attribution backfill duplicates a profile per role-holding
workspace and quarantines (never guesses) rows whose user holds the role
nowhere. Cross-workspace isolation is a column check (`workspace_id`), not a
membership query: a foreign workspace's URL 404s by the row's own scope.

### 2.2 Identity registry (AD-05) and the IdentityVault

Rows in `identity_registry` are created ONLY through
`App\Domains\Profiles\Services\IdentityVault::findOrCreate()` (normalise →
HMAC → transactional find-or-create with unique-violation retry):

- **Normalisation:** trim → uppercase → strip non-alphanumerics; empty ⇒ validation error.
- **Encryption at rest:** AES-256-GCM with a DEDICATED key
  (`IDENTITY_ENCRYPTION_KEY`, never APP_KEY directly), payload format
  `enc:v1:<base64(iv|tag|ciphertext)>` — the prefix doubles as the
  already-encrypted marker for the backfills.
- **Blind index:** `id_hash` = HMAC-SHA256(`document_type + "\n" + normalised`,
  `IDENTITY_BLIND_INDEX_KEY`); the document type is part of the HMAC input so a
  national ID and a passport with the same number remain distinct documents.
- **Key model:** production requires the two dedicated env keys (the vault
  refuses to construct without them); non-production derives purpose-separated
  keys from APP_KEY via domain-separated HKDF — documented deviation D1.
- **Exposure:** `id_hash` + `id_number_encrypted` are `$hidden` from every
  serialization; the decrypted number is a magic attribute (`id_number`) that is
  NOT appended, so it never serializes; the only default-visible representation
  is the masked accessor (`A••••••45`).
- **The dual-role case:** an owner profile and a client profile of the same
  person resolve the same document to the SAME registry row (find-or-create);
  the seeded dataset exercises this deliberately (owner A).

### 2.3 Profile → registry links (BR-16)

Profiles carry `identity_registry_id` behind a composite workspace-safe FK
`(workspace_id, identity_registry_id) → identity_registry(workspace_id, id)`
plus `UNIQUE(identity_registry_id)` (max one owner/client profile per
identity). Staff edits of `id_type` / `id_number` / `id_expiry_date` are
written through the vault: a number already registered to a DIFFERENT profile
in the workspace is a friendly validation error; the same number in a
DIFFERENT workspace is allowed.

### 2.4 Sensitive-data tiers (AD-02)

| Data | Storage | Reveal path |
|---|---|---|
| Identity document number | `identity_registry.id_number_encrypted` (dedicated key) | permission `view owner/client sensitive data` or self → dedicated `sensitive` payload + `sensitive_access` audit entry (actor, subject, fields — never values) |
| Bank account number / payout notes | `owner_profiles` encrypted casts (APP_KEY, Laravel `encrypted` — per §9 "encrypted casts", deliberately NOT the vault key) | same payload path; never logged |
| Hashes / ciphertext | `identity_registry` | never serialized, never logged, never exported |

Every reveal (`OwnerProfileController::show` with the permission, or self)
writes an activity entry under log name `sensitive_access`.

### 2.5 Lifecycle (blueprint §19)

`ProfileLifecycle` is the only writer of profile status:

- Owner: `pending → active` (verify; also reinstates from `suspended`), `pending/active → suspended`. Illegal transitions throw `InvalidProfileTransition` → 422.
- Client: `pending/inactive/blocked → active` (verify), `pending/active/inactive → blocked`.
- Verification stamps `verified_by_user_id`, `verified_at` and (when a phone is
  present) `phone_verified_at` — the BR-14 gate R2's property submission consumes.

### 2.6 Soft delete (AD-07)

Profile deletion is soft. Trashed profiles disappear from every surface
(index shows the member as profile-less again; show 404s), referenced rows
keep working (RESTRICT FKs), and re-creating a profile for the same
(workspace, user) is blocked by the unique constraint until the row is
restored — history is preserved, never silently overwritten.

### 2.7 user_id is RESTRICT

Deleting a user who still holds a profile is blocked at the database. The
admin user-deletion path surfaces a friendly error ("suspend or anonymise
instead") before the FK ever fires — the working agreement's "users are
banned/anonymised, never hard-deleted while referenced".

### 2.8 Client preferences

`client_preferences` carries the structured criteria (bedrooms, budget,
furnished, lease months) with a partial unique index
`client_preferences_one_default_per_client` (`client_profile_id WHERE
is_default = 1` — identical syntax on SQLite and PostgreSQL). The preferred-
location pivots hang off the PROFILE (not the preference row). Controller
store/update provision and sync the default row so the matching input never
drifts from the legacy snapshot columns. **BR-15** is enforced by a static
test: neither the schema columns, the fillable/casts, nor
`ClientPreference::matchingCriteria()` can ever contain sex or date of birth.

## 3. Migration mechanics

SQLite cannot ALTER an FK or drop a unique constraint, so the rebuilds run
through `App\Domains\Profiles\Services\RebuildSchema::copySwap()`:

1. create `<table>_backup` (plain columns, NO indexes — this is what releases
   the constraint names; SQLite index names are global and survive renames)
2. copy rows → drop original → create the new shape → copy back → drop backup

Every constraint/index in the rebuilt shapes carries an explicit canonical
name; each migration runs inside its own transaction, so a failure restores
the original table. PostgreSQL takes plain ALTERs (with constraint
drop/recreate for the user FK and the uniques).

`finalize_profiles` runs ONLY after validations V1–V6 pass
(`ProfileBackfillValidator`):

- **V1** no profile row without a workspace
- **V2** every registry ciphertext decrypts
- **V3** every stored `id_hash` equals the recomputed HMAC
- **V4** no duplicate `(workspace_id, document_type, id_hash)`
- **V5** every profile→registry link is same-workspace
- **V6** every bank value is encrypted-cast ciphertext (Crypt-decryptable)

A violation aborts the migration loudly, listing sample offenders — nothing is
dropped. The full legacy upgrade path is proven by
`tests/Feature/Profiles/ProfileRebuildMigrationTest.php`, which rolls the 12
R1 migrations back, plants genuinely legacy-shaped rows (NULL workspaces,
plaintext identity + bank columns) and replays them forward, including the
quarantine → V1-abort → "nothing was dropped" path.

## 4. Backend surfaces

Routes under `module:owner_profile` / `module:client_profile` (unchanged
permissions; no new permissions required for R1):

| Method | Route | Gate |
|---|---|---|
| GET | `/owners` · `/clients` | `view owner/client profiles` |
| POST | `/owners` · `/clients` | `manage owner/client profiles` (workspace-scoped unique) |
| GET/PUT | `/owners/{id}` · `/clients/{id}` | view/manage or self (self-edit on owners only for contact fields) |
| POST | `/owners/{id}/verify` · `/owners/{id}/suspend` · `/clients/{id}/verify` · `/clients/{id}/block` | manage; lifecycle service; 422 on illegal transitions |
| DELETE | `/owners/{id}` · `/clients/{id}` | manage; soft delete (AD-07) |

`CreateNewUser` stamps the registration-created profile with the joined
default workspace; profile creation is skipped when no workspace was attached
(`create_own` mode) — recorded as deviation D3.

## 5. Frontend surfaces (minimum per the roadmap's schema-first policy)

- Owners/Clients Index: lifecycle status chips (pending/active/suspended/blocked/no-profile) built from Command tokens.
- Owners/Clients Show: status + verified-at + phone-verified display, identity mask (client page), managed-by (client page), verify/suspend/block buttons through PrimeVue `ConfirmDialog` groups (never `window.confirm`), soft-delete button.
- Edit dialogs keep the same field sets; ID fields round-trip through the registry server-side, bank fields through the encrypted casts.
- i18n keys added to `resources/js/i18n/{en,no}.ts` and backend `lang/{en,no}/profiles.php` (the backend `profiles.*` keys used by Phase 2 controllers never had translations — R1 adds them).

## 6. Seeded dataset (ProfileDemoSeeder, roadmap §5.2 slice)

Workspace-scoped, idempotent (`firstOrCreate` everywhere), prerequisite-guarded
(runs after workspace/roles/geography/branch/property-type seeders):

- staff: Malé branch manager, property specialist (Malé + Hulhumalé), receptionist (Malé) — attached to `branch_user`
- owner A: active/verified, encrypted payout details, national ID `A0000001` through the vault — AND a client profile sharing the SAME registry row
- owner B: pending (stays unverified in R1)
- clients 1–3: preferences per the roadmap (Henveiru 1–2 BR ≤ 25k; Hulhumalé furnished 2–3 BR; Villingili budget studio) with islands + local-area pivots
- all identity numbers are synthetic and never stored in plaintext
