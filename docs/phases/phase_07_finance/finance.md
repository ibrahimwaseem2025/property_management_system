# finance.md — Financial management (Phase R7, HOUSING_4_RAAJJE)

## 1. What this phase built

The money pipeline, end to end: a lease activation births its ledger (deposit container + the advance and monthly rent schedules, inside the activation transaction); staff record append-only payments from bank evidence; allocations settle schedules under two-sided caps; the deposit liability moves with §17.5.6 discipline; the property's management agreement drives the fee (no universal commission); the month closes with owner payouts whose items reconcile to the header and whose statements are anonymised PDFs on the kit file system. Six domain services are the exclusive writers; the cash ledger refuses to be edited at four layers.

## 2. Job story

"When the month closes, the Branch Manager opens the finance area, sees each active lease's rent position (generated, paid, partial), records the client's bank-transfer receipt against the right month, approves the owner's payout after checking its reconciled items, and hands the owner a statement PDF that never mentions the tenant's name."

## 3. Data dictionary §7 (the finance rewrite — the R7 tables)

### 7.1 `rent_schedules` `[R7]` — receivables
| Column | Type | Null | Constraint | Allowed | Description |
|---|---|---|---|---|---|
| id | bigint | NO | PK | | |
| workspace_id | bigint | NO | FK cascade | | |
| lease_id | bigint | NO | FK RESTRICT (composite) | | |
| period_month | date | NO | first of month | | The charge's month — grouping never depends on the due day |
| charge_kind | string(20) | NO | | `advance_rent`,`monthly_rent` | BR-70's two charge kinds; part of the live-uniqueness key (R7-D1) |
| due_date | date | NO | | | The lease's start day clamped into the month (Feb 31 → Feb 28) |
| amount | decimal(12,2) | NO | CHECK > 0 | | |
| status | string(15) | NO | default `pending` | `pending`,`partial`,`settled`,`void` | Derived (BR-73); overdue is computed, never stored |
| generated_from | string(15) | NO | default `activation` | `activation`,`scheduler` | Provenance |
| settled_at / voided_at | timestamp | YES | | | Void carries a mandatory reason |

`UNIQUE(lease_id, period_month, charge_kind) WHERE status <> 'void'` (partial, both engines — R7-D1/D2). Index `(workspace_id, lease_id, status)`, `(due_date, status)`.

### 7.2 `payments` `[R7]` — append-only cash ledger (NFR-D01)
| Column | Type | Null | Constraint | Allowed | Description |
|---|---|---|---|---|---|
| id | bigint | NO | PK | | |
| workspace_id / branch_id | bigint | NO | FK | | branch = the lease's branch (BR-77 scoping) |
| lease_id | bigint | NO | FK RESTRICT (composite) | | |
| client_profile_id | bigint | NO | FK RESTRICT (composite) | | Snapshot of the lease's client |
| receipt_number | string(30) | NO | UNIQUE(workspace_id, receipt_number) | | `RCP-<segment>-#####` from the R2 sequence allocator |
| type | string(15) | NO | default `payment` | `payment`,`reversal`,`refund` | The direction (R7-D3) |
| amount | decimal(12,2) | NO | CHECK > 0 | | ALWAYS positive |
| method | string(20) | NO | | `cash`,`bank_deposit`,`bank_transfer` | WF-08 vocabulary |
| external_reference | string(80) | YES | | | Bank slip / transfer id — de-duplicates per method |
| paid_at | date | NO | | | Cash-basis month key |
| parent_payment_id | bigint | YES | self FK RESTRICT | | Set on reversals |
| recorded_by_user_id | bigint | NO | FK RESTRICT | | |
| proof_file_item_id | bigint | YES | FK SET NULL | | Deposit slip (portal phase) |
| notes | string(255) | YES | | | |

`UNIQUE(workspace_id, method, external_reference) WHERE external_reference IS NOT NULL` (partial). **No `updated_at`** — the row is written once; corrections are NEW rows (BR-71). Indexes `(workspace_id, lease_id, paid_at)`, `(workspace_id, client_profile_id)`, `(workspace_id, branch_id, paid_at)`, `(paid_at, type)`.

### 7.3 `payment_allocations` `[R7]` — the settlement join
| Column | Type | Null | Constraint | Description |
|---|---|---|---|---|
| payment_id | bigint | NO | FK CASCADE (composite) | Pure child |
| rent_schedule_id | bigint | YES | FK RESTRICT (composite) | Nullable for deposit/fee-side allocations (later ledger reuse) |
| amount | decimal(12,2) | NO | CHECK > 0 | Caps live in the service's locked transaction |
| status | string(15) | NO | default `active` | `active`,`reversed` — reversal is SOFT (actor + moment stamped, row kept) |

### 7.4 `security_deposits` + `deposit_transactions` `[R7]` — the liability ledger
One container per lease (`UNIQUE(workspace_id, lease_id)`, created at activation, zeroed, lease currency). Cached `total_deposited / total_deducted / total_refunded / balance` MUST equal Σ movements — asserted inside every write; a drifted cache refuses the write. Movements: `deposit` (reason optional) / `deduction` (reason MANDATORY — DB CHECK; actor RESTRICT) / `refund` (Branch Manager approval, capped at RECEIVED, writes the cash-side refund receipt too — R7-D5). Balance never negative.

### 7.5 `management_fees` `[R7]` — the fee row (BR-75, U5)
Snapshots the AGREEMENT's rule at calculation time: `rate_type` + `rate_snapshot` (percentage) or `fixed_amount_snapshot`, plus `agreement_reference` and the agreement id (RESTRICT). `computed_amount` from the period's NET cash received (reversals netted via the parent receipt's month — R7-D7). `UNIQUE(lease_id, period_month) WHERE status = 'active'` (partial); voided rows are the recompute trail. Missing/fee-less agreement → explicit 422, never a fallback.

### 7.6 `owner_payouts` (+ items + status history) `[R7]` — the settlement
Header: `gross_rent` (cash receipts of the period, per receipt), `fees_total` (the period's fee row), `net_amount` (gross − fees) — asserted against Σ items before save. Status walk `calculated → approved → paid` (`approve payouts` gates the last two steps; `paid` stamps the bank reference) + `void` from calculated/approved. `UNIQUE(lease_id, period_month) WHERE status <> 'void'` (partial — re-calc voids a calculated-only payout). Items: `rent` (linked to the receipt), `fee` (linked to the fee row), `adjustment` (reserved). History: the append-only who/why of every state move. Statement: `statement_file_item_id` → the anonymised PDF on the `owner_payout` morph (AR-13, ADR-011).

## 4. The append-only discipline (NFR-D01, four layers)

1. **Service shape** — `PaymentRecorder` exposes record/reverse/lastReceipt only; every write is one transaction.
2. **Model events** — `Payment::updating/deleting` throw `RuntimeException`.
3. **The builder** — `PaymentBuilder` refuses `delete()`/`forceDelete()` (mass statements bypass model events).
4. **Arch rules** — `Payment` and `OwnerPayout` are `toOnlyBeUsedIn` Finance (+ factories / Lease relations / provider registrations); a controller reaching for the ledger directly fails CI.

## 5. The money walks (as implemented)

- **Activation** → deposit container + advance schedule (if advance > 0) + one monthly schedule per term month, all inside the activation transaction.
- **Recording** → receipt number from the workspace sequence (transaction-bound; a rolled-back recording re-issues its increment) → allocation as a separate audit step.
- **Reversal** → a NEW row (`type=reversal`, parent link) + every active allocation soft-reversed in the same transaction; the original row is byte-identical afterwards.
- **Fee** → the property's active, fee-authoritative mandate → snapshot → `computed_amount` off the period's net cash.
- **Payout** → rent items (net per receipt) + the fee item → header reconciliation → `calculated` → Branch Manager `approved` → `paid` (bank reference) → statement PDF on demand.

## 6. Authorization matrix (BR-76/77)

| Role | Money surface |
|---|---|
| Admin | Global (super-admin) |
| Branch Manager | All six finance permissions incl. `approve payouts` (BR-74 refunds, payout approval/paid) |
| Staff (Specialist) | `view finance`, `record payments`, `manage allocations`, `manage deposits`, `manage fees` — NO `approve payouts` |
| Receptionist | NOTHING (BR-76) |
| Client | Own schedules/payments/deposit via `viewOwn` (identity-based; derived balances) |
| Owner | Own payouts + anonymised statements via `viewOwn` (ADR-011 payload) |

Branch isolation rides the lease: every finance row carries the lease's branch; `scopeVisibleTo` filters to the actor's branches (deny-by-default for branch-less users), and `PaymentRecorder` additionally refuses recorders off the lease's branch (R7-D9).

## 7. Seeded dataset (FinanceDemoSeeder)

The ACTIVE Malé lease (`LSE-ML-00001` from R6's walk): advance receipt allocated to the advance schedule; deposit receipt `15000.00` + one `500.00` deduction (`Unpaid damages — repainted bedroom wall`); month-1 rent paid in full (`BD-2026-1101`), month-2 rent PARTIAL (`5000.00` at the counter); the 7.5% agreement fee for month 1 (`1125.00` of 15000); month-1 payout **approved** (gross 25000 — advance + month 1, fees 1875, net 23125) with 2 history rows. Idempotent (re-seed no-ops on existing payments); prerequisite guards skip cleanly.

## 8. Blueprint deviation register (for owner review)

See `PHASE-LOG.md` §7 — R7-D1 (charge-kind unique key), R7-D2 (partial live-uniques), R7-D3 (positive amounts + typed direction), R7-D4 (four-layer append-only), R7-D5 (dual-ledger refunds), R7-D6 (fee-first payouts), R7-D7 (reversals key on the parent's month), R7-D8 (full-term activation schedules), R7-D9 (service-level branch authority), R7-D10 (seeder team context).
