# 04 — FINANCE HTTP (W4)

> Scope: `rent_schedules`, `payments`, `payment_allocations`, `security_deposits`
> (`deposit_transactions`), `management_fees`, `owner_payouts` (`owner_payout_items`,
> `owner_payout_status_history`), `OwnerStatementPayload`.
> **No `app/Domains/Finance/Http/` directory or finance route exists today.**
> Every route in §B is `PROPOSED`.
> Module gate: `module:finance` (module row seeded by `ModuleSeeder.php`).

**Critical schema fact:** `payments` has **no `status` column**. A payment is an
append-only ledger row with `type = payment|reversal|refund`, a positive `amount`, a
`method`, optional `external_reference`, `paid_at`, `parent_payment_id`,
`recorded_by_user_id`, `proof_file_item_id`, `notes`, `receipt_number`. Paid / partial /
overdue is **derived** from `rent_schedules.status` (`pending|partial|settled|void`).
Do not add or expect a payment status column; expose derived schedule status.

---

## A. Existing implementation inventory

### Models
| File | Notes |
|---|---|
| `app/Domains/Finance/Models/RentSchedule.php` | `rent_schedules`; fillable: `workspace_id, lease_id, period_month, due_date, amount, charge_kind, status, generated_from, settled_at, voided_at, void_reason`. Casts: `charge_kind` → `ScheduleChargeKind` (`advance_rent, monthly_rent`), `status` → `RentScheduleStatus` (`pending, partial, settled, void`), `generated_from` → `ScheduleSource` (`activation, scheduler`). Scopes `open`, `byDueDate`. Relation `lease`, `allocations`. |
| `app/Domains/Finance/Models/Payment.php` | `payments`; `UPDATED_AT = null`; custom `PaymentBuilder` throws on `delete()`/`forceDelete()` (append-only). Fillable: `workspace_id, branch_id, lease_id, client_profile_id, receipt_number, type, amount, method, external_reference, paid_at, parent_payment_id, recorded_by_user_id, proof_file_item_id, notes`. Casts: `type` → `PaymentType` (`payment, reversal, refund`), `method` → `PaymentMethod` (`cash, bank_deposit, bank_transfer`), `amount` decimal:2, `paid_at` date. Relations: `lease`, `client`, `branch`, `recordedBy`, `parent`, `reversals`, `allocations`. `scopeVisibleTo($query, User)` (BR-77 branch scope — see `00` §3 anomaly). |
| `app/Domains/Finance/Models/PaymentAllocation.php` | `payment_allocations`; fillable: `workspace_id, payment_id, rent_schedule_id, amount, status, reversed_at, reversed_by_user_id`. Casts: `status` → `PaymentAllocationStatus` (`active, reversed`). Relations `payment`, `schedule`, `reversedBy`. |
| `app/Domains/Finance/Models/SecurityDeposit.php` | `security_deposits`; fillable: `workspace_id, lease_id, currency_code, total_deposited, total_deducted, total_refunded, balance`. Relations `lease`, `transactions`. |
| `app/Domains/Finance/Models/DepositTransaction.php` | `deposit_transactions`; `UPDATED_AT = null`; fillable: `workspace_id, security_deposit_id, type, amount, reason, actor_id, reference, occurred_at`. Casts: `type` → `DepositTransactionType` (`deposit, deduction, refund`). |
| `app/Domains/Finance/Models/ManagementFee.php` | `management_fees`; fillable: `workspace_id, lease_id, property_management_agreement_id, agreement_reference, rate_type, rate_snapshot, fixed_amount_snapshot, period_month, computed_amount, status, voided_at, void_reason, calculated_by_user_id`. Casts: `rate_type` → `AgreementFeeType` (from `Property` domain), `status` → `ManagementFeeStatus` (`active, void`). |
| `app/Domains/Finance/Models/OwnerPayout.php` | `owner_payouts`; implements `FileOwner` (statement tree). Fillable: `workspace_id, branch_id, owner_profile_id, lease_id, period_month, gross_rent, fees_total, net_amount, status, payout_reference, calculated_by_user_id, approved_by_user_id, approved_at, paid_at, statement_file_item_id`. Casts: `status` → `PayoutStatus` (`calculated, approved, paid, void`). Relations: `ownerProfile`, `branch`, `lease`, `calculatedBy`, `approvedBy`, `statementFileItem`, `items`, `statusHistory`. `scopeVisibleTo($query, User)` (BR-77 branch scope — anomaly above). `canManageFiles`/`canViewFiles` (owner self-read of statement). |
| `app/Domains/Finance/Models/OwnerPayoutItem.php` | `owner_payout_items`; `UPDATED_AT = null`; fillable: `workspace_id, owner_payout_id, lease_id, payment_id, management_fee_id, item_type, amount, description`. Casts: `item_type` → `PayoutItemType` (`rent, fee, adjustment`). |
| `app/Domains/Finance/Models/OwnerPayoutStatusHistory.php` | append-only; `scopeChronological`. |

### Services and exact signatures
| File | Methods |
|---|---|
| `app/Domains/Finance/Services/PaymentRecorder.php` | `record(Lease $lease, User $recorder, array $data): Payment` — `$data` keys: `amount`, `method` (enum or value), `paidAt` (date string, required), `type` (default `payment`; `PaymentType`), `externalReference`, `proofFileItemId`, `notes`. Enforces BR-76 branch via `assertRecorderOnLeaseBranch()` (`AuthorizationException`), allocates receipt via `ReferenceAllocator` (`SequenceType::Payment`), maps external-reference dedup `QueryException` to a 422 `ValidationException`, notifies client+owner after commit (BR-85). `reverse(Payment $payment, User $manager, string $reason): Payment` (only `payment` type, not already reversed, reason required; creates linked reversal + reverseAllForPayment inside a transaction). `lastReceipt(Lease $lease): ?Payment`. |
| `app/Domains/Finance/Services/AllocationService.php` | `allocate(Payment $payment, User $actor, array $plan = []): array` — `$plan` maps `rent_schedule_id => amount`; empty plan auto-allocates oldest-due-first. Locks payment + schedules; caps at remaining payment and schedule room; derives schedule statuses; returns created/report (shape — verify return array keys in implementation before shaping HTTP response). `reverseAllocation(PaymentAllocation $allocation, User $actor, string $reason): void`; `reverseAllForPayment(Payment $payment, User $actor, string $reason): int`; `availableAmount(Payment $payment): string`. |
| `app/Domains/Finance/Services/DepositService.php` | `ensureForLease(Lease $lease): SecurityDeposit` (called at activation); `recordMovement(SecurityDeposit $deposit, User $actor, DepositTransactionType $type, string $amount, ?string $reason = null, ?string $reference = null): DepositTransaction` (deduction requires reason; never negative; asserts cached totals); `refund(SecurityDeposit $deposit, User $approver, string $amount, string $reason, PaymentMethod $method = PaymentMethod::BankTransfer): DepositTransaction` (requires `approve payouts`; caps at `total_deposited`; writes refund `Payment` + deposit movement atomically). |
| `app/Domains/Finance/Services/FeeCalculator.php` | `calculate(Lease $lease, string $periodMonth, User $actor): ManagementFee`; `voidFee(ManagementFee $fee, User $actor, string $reason): void`; `recalculate(Lease $lease, string $periodMonth, User $actor): ManagementFee`; `netCashReceived(Lease $lease, Carbon $period): string`. Fee terms come from the property's active management agreement (U5/UD-03). |
| `app/Domains/Finance/Services/PayoutCalculator.php` | `calculate(Lease $lease, string $periodMonth, User $actor): OwnerPayout`; `approve(OwnerPayout $payout, User $manager): void` (requires `approve payouts`, status `calculated`); `markPaid(OwnerPayout $payout, User $manager, string $bankReference): void`; `void(OwnerPayout $payout, User $actor, string $reason): void` (paid cannot be voided); `generateStatement(OwnerPayout $payout, User $actor): FileItem` (renders `OwnerStatementPayload` HTML → PDF via `ContractPdfEngine` seam; stores file item owned by payout). |
| `app/Domains/Finance/Services/ScheduleGenerator.php` | `generateOnActivation(Lease $lease, User $actor): void` (called by `LeaseLifecycle::activate`); `generateRolling(Lease $lease, ?User $actor = null, ?int $horizonMonths = null): int`; `voidSchedule(RentSchedule $schedule, User $actor, string $reason): void` (refuses settled); `monthlyDueDate(Carbon $periodMonth, int $startDay): Carbon`. |
| `app/Domains/Finance/Services/OwnerStatementPayload.php` | `static for(OwnerPayout $payout): array` → keys `payout {reference, period_month, status, gross_rent, fees_total, net_amount, approved_at, paid_at}`, `property {label}`, `tenant {label: 'Tenant (anonymised)'}`, `statement {lines: [{type, description, amount}], generated_for: 'owner', html}`. No tenant names. |

### Console commands (existing, scheduled — no HTTP needed)
- `app/Domains/Finance/Console/GenerateSchedules.php` (`finance:generate-schedules`)
- `app/Domains/Finance/Console/CalculatePayouts.php` (`finance:calculate-payouts`)

### Enums (all in `app/Domains/Finance/Enums/`)
`DepositTransactionType` (`deposit, deduction, refund`), `ManagementFeeStatus` (`active, void`), `PaymentAllocationStatus` (`active, reversed`), `PaymentMethod` (`cash, bank_deposit, bank_transfer`), `PaymentType` (`payment, reversal, refund`), `PayoutItemType` (`rent, fee, adjustment`), `PayoutStatus` (`calculated, approved, paid, void`), `RentScheduleStatus` (`pending, partial, settled, void`), `ScheduleChargeKind` (`advance_rent, monthly_rent`), `ScheduleSource` (`activation, scheduler`).

### Policies (registered in `AppServiceProvider`)
- `PaymentPolicy`: `view` (`view finance` or `record payments` + workspace); `record` (`record payments`, no row — workspace arg); `viewOwn` (client identity via `client_profile_id`). **No `reverse` action exists.**
- `RentSchedulePolicy`: `view` (`view finance` or `record payments` + workspace); `viewOwn` (client identity via lease's `client_profile_id`). No manage action (schedules are generated/voided by services; void not exposed unless added).
- `PaymentAllocationPolicy`: `view` (`view finance` or `manage allocations`); `manage` (`manage allocations`).
- `SecurityDepositPolicy`: `view` (`view finance` or `manage deposits`); `manage` (`manage deposits`); `approvePayout` (`approve payouts` — BR-74 refund gate); `viewOwn` (client identity via lease).
- `ManagementFeePolicy`: `view` (`view finance` or `manage fees`); `manage` (`manage fees`).
- `OwnerPayoutPolicy`: `view` (`view finance` or `approve payouts`); `approve` (`approve payouts`); `viewOwn` (owner identity via `owner_profile_id`). **No `markPaid`/`void`/`statement` policy action** — use `approve` for manager money-out actions and `view`/`viewOwn` for statement read/download; document mapping clearly in controller.
- **No `BranchAccess` wiring** in any finance policy (docblocks only).

### Migrations (verified columns)
- `2026_07_01_000000_create_rent_schedules_table.php`: `workspace_id, lease_id, period_month, charge_kind, due_date, amount, status, generated_from, settled_at, voided_at, void_reason`.
- `2026_07_01_000100_create_payments_table.php`: `workspace_id, branch_id, lease_id, client_profile_id, receipt_number, type, amount, method, external_reference, paid_at, parent_payment_id, recorded_by_user_id, proof_file_item_id, notes, created_at` (**no `status`**).
- `2026_07_01_000200_create_payment_allocations_table.php`: `workspace_id, payment_id, rent_schedule_id, amount, status, reversed_at, reversed_by_user_id`.
- `2026_07_01_000300_create_security_deposits_table.php`: `workspace_id, lease_id, currency_code, total_deposited, total_deducted, total_refunded, balance`.
- `2026_07_01_000400_create_deposit_transactions_table.php`: `workspace_id, security_deposit_id, type, amount, reason, actor_id, reference, occurred_at, created_at`.
- `2026_07_01_000500_create_management_fees_table.php`: `workspace_id, lease_id, property_management_agreement_id, agreement_reference, rate_type, rate_snapshot, fixed_amount_snapshot, period_month, computed_amount, status, voided_at, void_reason, calculated_by_user_id`.
- `2026_07_01_000600_create_owner_payouts_table.php`: `workspace_id, branch_id, owner_profile_id, lease_id, period_month, gross_rent, fees_total, net_amount, status, payout_reference, calculated_by_user_id, approved_by_user_id, approved_at, paid_at, statement_file_item_id`.
- `2026_07_01_000700_create_owner_payout_items_table.php`: `workspace_id, owner_payout_id, lease_id, payment_id, management_fee_id, item_type, amount, description, created_at`.
- `2026_07_01_000800_create_owner_payout_status_history_table.php`.

### Existing tests (service/policy level — **no HTTP tests**)
- `tests/Feature/Finance/PaymentLedgerTest.php` (185), `AllocationTest.php` (188), `DepositTest.php` (114), `ManagementFeeTest.php` (122), `PayoutTest.php` (155), `ScheduleGenerationTest.php` (140), `FinanceAuthorizationTest.php` (204).

### Existing operations vs gaps
**Existing:** schedules on activation/rolling, void; payment recording + reversal; allocation/reversal with locks/caps; deposit container/movement/refund; fee calculate/void/recalculate; payout calculate/approve/markPaid/void/generateStatement; anonymised statement payload; BR-76/BR-77 branch checks in services/scopes.
**Missing:**
1. HTTP layer (controllers/routes/FormRequests/Inertia pages/tests).
2. `BranchAccess` in all finance policies; reconcile `Payment::scopeVisibleTo` / `OwnerPayout::scopeVisibleTo` with `BranchAccess` (`00` §3 — super-admin/Admin-role anomaly).
3. **Reversal permission decision:** `PaymentRecorder::reverse()` takes a `$manager` and checks only type/reason/duplicate — no permission check inside the service, and `PaymentPolicy` has no `reverse` action. Before exposing `POST /payments/{payment}/reverse` the implementation must decide and enforce the gate (proposed: `approve payouts` or a new `reverse payments` permission — **OPEN, needs decision**; do not silently pick one). Same for `PayoutCalculator::void` (no permission check in service; `void`/`markPaid` gated only by controller policy `approve`).
4. No HTTP for `OwnerStatementPayload` directly; it is consumed by `generateStatement` + owner payout read.
5. No refund/void request models (not needed; service methods take reason).
6. **Client "pay online"** (payment gateway) — no gateway integration; payments are recorded by staff with method/reference/proof (client story asks to enter reference/upload proof). A client-initiated payment submission is **BLOCKED / not designed** (no client writer; `PaymentRecorder` is staff-branch-scoped). Mark descoped for this phase.

---

## B. HTTP route contract

Mounted in `routes/workspace.php` inside `Route::middleware('module:finance')->group(...)`. All PROPOSED. Staff routes require finance permissions; portal routes are identity-based `viewOwn`.

### Staff routes (`Finance\Http\Controllers\{RentScheduleController,PaymentController,PaymentAllocationController,SecurityDepositController,ManagementFeeController,OwnerPayoutController}`)

| Method | URI | Route name | Middleware | Module gate | Role/permission gate | Status |
|---|---|---|---|---|---|---|
| GET | `/finance/rent-schedules` | `finance.rent-schedules.index` | — | `module:finance` | `view finance` or `record payments`; branch-scoped | PROPOSED |
| GET | `/finance/rent-schedules/{rentSchedule}` | `finance.rent-schedules.show` | — | `module:finance` | `RentSchedulePolicy::view` + branch | PROPOSED |
| GET | `/finance/payments` | `finance.payments.index` | — | `module:finance` | `view finance` or `record payments`; branch-scoped | PROPOSED |
| GET | `/finance/payments/{payment}` | `finance.payments.show` | — | `module:finance` | `PaymentPolicy::view` + branch | PROPOSED |
| POST | `/leases/{lease}/payments` | `finance.payments.store` | `throttle:30,1` | `module:finance` | `record payments`; BR-76 branch check inside `PaymentRecorder` | PROPOSED |
| POST | `/finance/payments/{payment}/reverse` | `finance.payments.reverse` | `throttle:30,1` | `module:finance` | **OPEN** — reversal permission decision needed (§A gap 3); `reason` required | **BLOCKED** (decision) |
| POST | `/finance/payments/{payment}/allocate` | `finance.payments.allocate` | `throttle:30,1` | `module:finance` | `manage allocations` + branch | PROPOSED |
| POST | `/finance/payment-allocations/{paymentAllocation}/reverse` | `finance.allocations.reverse` | `throttle:30,1` | `module:finance` | `PaymentAllocationPolicy::manage` (`manage allocations`) + branch; `reason` required | PROPOSED |
| GET | `/finance/security-deposits` | `finance.deposits.index` | — | `module:finance` | `view finance` or `manage deposits`; branch-scoped | PROPOSED |
| GET | `/finance/security-deposits/{securityDeposit}` | `finance.deposits.show` | — | `module:finance` | `SecurityDepositPolicy::view` + branch | PROPOSED |
| POST | `/finance/security-deposits/{securityDeposit}/movements` | `finance.deposits.movements` | `throttle:30,1` | `module:finance` | `SecurityDepositPolicy::manage` (`manage deposits`) + branch; deduction `reason` required | PROPOSED |
| POST | `/finance/security-deposits/{securityDeposit}/refund` | `finance.deposits.refund` | `throttle:30,1` | `module:finance` | `SecurityDepositPolicy::approvePayout` (`approve payouts`) + branch (BR-74) | PROPOSED |
| GET | `/finance/management-fees` | `finance.fees.index` | — | `module:finance` | `view finance` or `manage fees`; branch-scoped | PROPOSED |
| GET | `/finance/management-fees/{managementFee}` | `finance.fees.show` | — | `module:finance` | `ManagementFeePolicy::view` + branch | PROPOSED |
| POST | `/leases/{lease}/fees` | `finance.fees.calculate` | `throttle:30,1` | `module:finance` | `manage fees` + branch (fee from active agreement) | PROPOSED |
| POST | `/finance/management-fees/{managementFee}/void` | `finance.fees.void` | `throttle:30,1` | `module:finance` | `manage fees` + branch; `reason` required | PROPOSED |
| GET | `/finance/owner-payouts` | `finance.payouts.index` | — | `module:finance` | `view finance` or `approve payouts`; branch-scoped | PROPOSED |
| GET | `/finance/owner-payouts/{ownerPayout}` | `finance.payouts.show` | — | `module:finance` | `OwnerPayoutPolicy::view` + branch | PROPOSED |
| POST | `/finance/owner-payouts/{ownerPayout}/approve` | `finance.payouts.approve` | `throttle:30,1` | `module:finance` | `OwnerPayoutPolicy::approve` (`approve payouts`) + branch | PROPOSED |
| POST | `/finance/owner-payouts/{ownerPayout}/mark-paid` | `finance.payouts.mark-paid` | `throttle:30,1` | `module:finance` | `OwnerPayoutPolicy::approve` (`approve payouts`); `bank_reference` required | PROPOSED |
| POST | `/finance/owner-payouts/{ownerPayout}/void` | `finance.payouts.void` | `throttle:30,1` | `module:finance` | `OwnerPayoutPolicy::approve` (`approve payouts`); `reason` required | PROPOSED |
| POST | `/finance/owner-payouts/{ownerPayout}/statement` | `finance.payouts.statement` | `throttle:10,1` | `module:finance` | `OwnerPayoutPolicy::view`/`approve` (staff generates statement) + branch | PROPOSED |

### Client portal routes (`Finance\Http\Controllers\ClientFinanceController`)

| Method | URI | Route name | Middleware | Module gate | Role/permission gate | Status |
|---|---|---|---|---|---|---|
| GET | `/my/finance/schedules` | `finance.client.schedules.index` | — | `module:finance` | Identity: `RentSchedulePolicy::viewOwn` (client's own lease schedules) | PROPOSED |
| GET | `/my/finance/payments` | `finance.client.payments.index` | — | `module:finance` | `PaymentPolicy::viewOwn` (own receipts) | PROPOSED |
| GET | `/my/finance/payments/{payment}` | `finance.client.payments.show` | — | `module:finance` | `PaymentPolicy::viewOwn` | PROPOSED |
| GET | `/my/finance/deposit` | `finance.client.deposit.show` | — | `module:finance` | `SecurityDepositPolicy::viewOwn` | PROPOSED |

### Owner portal routes (`Finance\Http\Controllers\OwnerFinanceController`)

| Method | URI | Route name | Middleware | Module gate | Role/permission gate | Status |
|---|---|---|---|---|---|---|
| GET | `/owner/finance/payouts` | `finance.owner.payouts.index` | — | `module:finance` | Identity: `OwnerPayoutPolicy::viewOwn` (own payouts) | PROPOSED |
| GET | `/owner/finance/payouts/{ownerPayout}` | `finance.owner.payouts.show` | — | `module:finance` | `OwnerPayoutPolicy::viewOwn`; returns anonymised `OwnerStatementPayload` shape only | PROPOSED |
| GET | `/owner/finance/payouts/{ownerPayout}/statement` | `finance.owner.payouts.statement.download` | — | `module:finance` | `OwnerPayoutPolicy::viewOwn`; download the payout's `statement_file_item_id` via `canViewFiles` (owner self-read) | PROPOSED |

**NOT REQUIRED / BLOCKED:**
- Client online payment / proof upload — no client writer/gateway; blocked (see §A gap 6).
- Payment status column/endpoint — schema has none; expose derived `rent_schedules.status`.
- Direct schedule creation/void endpoints — schedules are generated by `ScheduleGenerator` (activation/scheduler) and voided by service (`voidSchedule` exists but there is no service caller in HTTP yet; exposing a staff void-schedule endpoint would need a policy decision — **not in scope this phase**, mark NOT REQUIRED/OPEN).

---

## C. Controller architecture

| Controller | Responsibility |
|---|---|
| `RentScheduleController` | Staff finance schedule index/show (branch-scoped). |
| `PaymentController` | Staff payment index/show + record on a lease (`PaymentRecorder::record`) + allocation action; reversal only after decision. |
| `PaymentAllocationController` | Reverse allocation (`AllocationService::reverseAllocation`). |
| `SecurityDepositController` | Deposit index/show, movement (`recordMovement`), refund (`refund`). |
| `ManagementFeeController` | Fee index/show, calculate on a lease (`FeeCalculator::calculate`), void. |
| `OwnerPayoutController` | Payout index/show, approve/mark-paid/void, generate statement (`PayoutCalculator::generateStatement`). |
| `ClientFinanceController` | Client portal schedules/payments/deposit via `viewOwn` policies. |
| `OwnerFinanceController` | Owner portal payouts + statement download via `viewOwn`; payload via `OwnerStatementPayload::for()`. |

Rules:
- Controllers never write `payments`, `payment_allocations`, `deposit_transactions`, `management_fees`, `owner_payouts` rows directly — only the named services.
- Branch scoping: after `BranchAccess` wiring, staff index queries scope `branch_id`; payment record is already branch-guarded by `PaymentRecorder` (HTTP must still map its `AuthorizationException` to **403**, not 500; document in controller `abort_unless` or let Laravel render 403).
- Service `ValidationException` → 422 (business gates: caps, insufficient amount, fee not calculated, no receipts, already reversed, negative balance, missing reason).
- `AuthorizationException` from `PaymentRecorder::assertRecorderOnLeaseBranch` / `DepositService::refund` permission checks → 403 (Laravel default for `AuthorizationException`); do not catch it into 422 unless the service already raises `ValidationException` for a business condition (refund permission raises `ValidationException` → 422 per service code).
- `OwnerStatementPayload::for()` is the only owner-facing shape; never expose `owner_payout_items` raw rows or lease/client identity to owners.
- Broadcasts: `broadcastResourceChanged('finance', '<action>', <rowId>, <workspaceId>)` after list-visible mutations (payments, allocations, deposits, fees, payouts).
- Statement download: use the payout's `statement_file_item_id` and the existing file authorization/download path (`OwnerPayout::canViewFiles` allows the owner). Return 404 when no statement file exists.
- Pagination + filters: index endpoints must paginate; filter by branch intersect; optional `lease_id`, `status`, `period_month`, `q` (receipt/payout reference) — only fields that exist.

## D. FormRequest contracts

Location `app/Domains/Finance/Http/Requests/`.

| FormRequest | Fields (bold required) | Rules |
|---|---|---|
| `RecordPaymentRequest` | **`amount`**, **`method`**, **`paid_at`**, `type` nullable, `external_reference` nullable, `proof_file_item_id` nullable, `notes` nullable | `amount` numeric > 0 (DB CHECK + service); `method` in `PaymentMethod`; `paid_at` date; `type` in `PaymentType` (default `payment`); `external_reference` nullable string max 255 (dedup by partial unique → 422); `proof_file_item_id` nullable workspace file item owned/visible to actor (or null); `notes` nullable string. Map to `$data` keys `amount, method, paidAt, type, externalReference, proofFileItemId, notes` |
| `AllocatePaymentRequest` | `plan` nullable array of `{rent_schedule_id, amount}` | each `rent_schedule_id` belongs to the payment's lease + workspace; each `amount` numeric > 0; service caps/enforces remainder; empty/omitted plan = auto oldest-first |
| `ReversePaymentRequest` (BLOCKED) | **`reason`** | string max 500; permission gate OPEN |
| `ReverseAllocationRequest` | **`reason`** | string max 500 |
| `RecordDepositMovementRequest` | **`type`**, **`amount`**, `reason` nullable, `reference` nullable | `type` in `DepositTransactionType`; `amount` numeric > 0; `reason` required_if `type` = `deduction` (service too); `reference` nullable string |
| `RefundDepositRequest` | **`amount`**, **`reason`**, `method` nullable | `amount` numeric > 0; `method` in `PaymentMethod` (default bank transfer); service caps at `total_deposited` and requires `approve payouts` |
| `CalculateFeeRequest` | **`period_month`** | date / `YYYY-MM` format; service rejects when no active agreement (422) |
| `VoidFeeRequest` | **`reason`** | string max 500 |
| `MarkPayoutPaidRequest` | **`bank_reference`** | string max 255 |
| `VoidPayoutRequest` | **`reason`** | string max 500 |
| (Payout calculate) | **`period_month`** on `POST /leases/{lease}/payouts` if exposed | Currently payout calculation is scheduled (`finance:calculate-payouts`) and has no HTTP route proposed; if staff need a manual calculate action, add a route + permission decision first — **not proposed here** |

Service-owned business rules: BR-76 branch recording, payment amount > 0, dedup, caps (payment remainder, schedule room), reversal only on plain receipt/once, deposit deduction reason/negative balance/refund cap, fee agreement source, payout fee-first/no receipts/period lock, four-eyes approval permission, paid payout immutability, statement anonymization.

## E. Policy and authorization matrix

| Operation | System Admin | Branch Manager | Property Specialist (`Staff`) | Receptionist | Property Owner | Client |
|---|---|---|---|---|---|---|
| Finance schedule/payment/deposit/fee/payout read (staff) | ✅ | ✅ `view finance` | ✅ `view finance` | ⛔ (no finance permission — BR-76) | ⛔ | ⛔ |
| Record payment | ✅ | ✅ `record payments` | ✅ `record payments` (branch check BR-76) | ⛔ | ⛔ | ⛔ |
| Allocate / reverse allocation | ✅ | ✅ `manage allocations` | ✅ `manage allocations` | ⛔ | ⛔ | ⛔ |
| Deposit movement | ✅ | ✅ `manage deposits` | ✅ `manage deposits` | ⛔ | ⛔ | ⛔ |
| Deposit refund | ✅ | ✅ `approve payouts` (BR-74) | ⛔ (no `approve payouts`) | ⛔ | ⛔ | ⛔ |
| Fee calculate/void | ✅ | ✅ `manage fees` | ✅ `manage fees` | ⛔ | ⛔ | ⛔ |
| Payout approve / mark paid / void | ✅ | ✅ `approve payouts` (BR-77) | ⛔ | ⛔ | ⛔ | ⛔ |
| Payout statement generate (staff) | ✅ | ✅ `view finance`/`approve payouts` | ✅ `view finance` (generate action policy mapping to decide: propose `approve payouts` or `view finance`) | ⛔ | ⛔ | ⛔ |
| Client own schedules/payments/deposit | — | — | — | — | ⛔ | 🔑 `viewOwn` |
| Owner own payouts + statement download | — | — | — | — | 🔑 `viewOwn` + `canViewFiles` | ⛔ |

Constraints:
- **Workspace isolation:** policy workspace backstop; foreign-workspace rows 404.
- **Branch isolation (prerequisite):** add `BranchAccess` to finance staff policies/index scopes; reconcile `Payment::scopeVisibleTo` / `OwnerPayout::scopeVisibleTo` anomalies. `PaymentRecorder` BR-76 check stays (it enforces the branch assignment independently of workspace `Admin` role — preserve it; super admin bypasses).
- **Receptionist:** no financial access at all (BR-76).
- **Four-eyes:** payout approval and deposit refund require `approve payouts`; Staff lacks it. Payout approval service checks permission too.
- **Client self-service:** only own lease's schedules/payments/deposit via `viewOwn`; never accept another client's id.
- **Owner privacy:** payouts/statement payload must be the anonymised `OwnerStatementPayload` shape; no tenant names, no client profile ids, no other owners' payouts. Never expose raw `owner_payout_items` payment/lease links that reveal client identity.

## F. Request, response and Inertia contracts

| Page | Component | Props |
|---|---|---|
| Rent schedules | `Finance/RentSchedules/Index` | `schedules: {data: ScheduleRow[], ...pagination}`, `filters: {status, branch_id, lease_id, period_month}` |
| Payments | `Finance/Payments/Index` | `payments: {data: PaymentRow[], ...pagination}`, `filters: {branch_id, lease_id, method, type, q}` |
| Payment detail | `Finance/Payments/Show` | `payment: PaymentDetail`, `allocations: [AllocationRow]`, `can_allocate`, `can_reverse` |
| Deposits | `Finance/Deposits/Index` / `Show` | `deposits: {...}`, `deposit: DepositDetail` with `transactions` |
| Fees | `Finance/Fees/Index` / `Show` | `fees: {...}`, `fee: FeeDetail` |
| Payouts | `Finance/Payouts/Index` / `Show` | `payouts: {...}`, `payout: PayoutDetail` (staff sees items; owner portal uses the anonymised shape only) |
| Client finance | `Finance/Client/Index` (or per tab) | `schedules`, `payments`, `deposit` — own rows only |
| Owner payouts | `Finance/Owner/PayoutsIndex` / `Show` | `payouts: {...}`, `statement: OwnerStatementPayload::for($payout)` (no raw items) |

Proposed shapers:
- `ScheduleRow`: `id, period_month, due_date, amount, charge_kind, status, generated_from, settled_at, voided_at, lease: {id, lease_reference}`, `outstanding_amount` (derived if available; otherwise omit — do not invent a column), `allocations_total` (derived). Derive paid/partial/overdue from `status` + `due_date` in the shaper (label computed, not a DB column).
- `PaymentRow`: `id, receipt_number, type, amount, method, paid_at, external_reference, notes, branch: {id, name}, lease: {id, lease_reference}, client_profile: {id}, recorded_by: {id, first_name, last_name} | null, proof_file_item_id`. No `status` field.
- `PaymentDetail`: row + `parent_payment_id`, `reversals: [{id, receipt_number, amount, notes, created_at}]`, `allocations: [{id, rent_schedule_id, amount, status, reversed_at, reversed_by_user_id}]`.
- `DepositDetail`: `id, lease: {id, lease_reference}, currency_code, total_deposited, total_deducted, total_refunded, balance`, `transactions: [{id, type, amount, reason, actor_id, reference, occurred_at}]`.
- `FeeDetail`: `id, lease: {id, lease_reference}, agreement_reference, rate_type, rate_snapshot, fixed_amount_snapshot, period_month, computed_amount, status, voided_at, void_reason`.
- `PayoutDetail` (staff): `id, payout_reference, period_month, status, gross_rent, fees_total, net_amount, approved_at, paid_at, owner_profile: {id}, lease: {id, lease_reference}, items: [{id, item_type, amount, description, payment_id, management_fee_id}], status_history`.
- `OwnerStatementPayload` (owner portal) — exact shape from `OwnerStatementPayload::for()` (§A), do not add fields.
- `ClientPaymentRow`: own receipt fields only (`id, receipt_number, type, amount, method, paid_at, status_label? derived from schedule not payment`); no internal `recorded_by` identity or branch internals.

**Nonexistent fields flagged:** no `payments.status`, no `payments.updated_at` (created-at-only), no `rent_schedules.amount_paid`/`balance` column (derived from allocations), no `owner_payouts.tenant_*` fields, no `bank_reference` on lease (payout uses `payout_reference` for the bank reference on `markPaid`), no `management_fees.rate` universal constant.

## G. Pest v4 feature test matrix

Existing tests (keep): 7 files in §A (58 `it()` cases). **Proposed** `tests/Feature/Finance/FinanceHttpTest.php`:

| Area | Proposed tests |
|---|---|
| Schedules/payments read | guest redirect; user without `view finance`/`record payments` (Receptionist) → 403; Staff/BM/Admin read; branch-scoped index (UD-01); foreign workspace 404; cross-branch 404 for restricted staff, allowed for Admin/BM; filters + pagination; derived status label reflects `rent_schedules.status`; response has no `status` key on payments |
| Record payment | `record payments` staff records on own-branch lease → 201/redirect + payment row + receipt sequence + notification (faked); wrong-branch staff → 403 (BR-76); Receptionist → 403/404; amount ≤ 0 → 422; unknown method → 422; duplicate external reference → 422; cross-workspace lease → 404; proof file unauthorized → 422 |
| Allocate | auto allocation oldest-first settles schedule; explicit partial plan leaves remainder; over-payment allocation capped → 422; allocation on reversal/refund payment → 422; schedule from another lease → 422; `manage allocations` missing → 404/403; reverse allocation with reason restores schedule status; reverse without reason → 422 |
| Reversal | route absent until decision; if decision lands: authorized actor creates linked reversal + soft-reverses allocations + never mutates original; second reversal → 422; unauthorized → denied. **Do not implement until the permission decision in §A gap 3 is resolved.** |
| Deposits | movement deposit/deduction/refund rows with totals equal to Σ movements; deduction without reason → 422; negative balance → 422; refund requires `approve payouts` (Staff denied 404/403; BM allowed) and caps at `total_deposited` → 422; client `viewOwn` sees own deposit only (other client 404) |
| Fees | calculate from active agreement; missing agreement → 422; duplicate active fee handled by service; void with reason; void without reason → 422; Staff/BM `manage fees`; Receptionist denied |
| Payouts | Staff cannot approve/mark-paid/void (no `approve payouts`); BM/Admin approve calculated payout; approve non-calculated → 422; mark paid with bank reference; void with reason; paid payout cannot be void → 422; payout index branch scoped (verify super-admin/Admin anomaly fix); owner sees own payouts only (other owner 404); statement generated as file item; owner statement download authorized and payload has `tenant.label = 'Tenant (anonymised)'`, no tenant name; statement download without file → 404 |
| Privacy | statement/payout/owner payload key tests; no tenant name, no client profile id, no internal staff data on owner/client surfaces |
| Broadcast/regression | resource change dispatched on mutations; existing 58 tests unchanged |

## H. Dependencies and implementation order

**Prerequisites:** `00` §13 row W4 — `BranchAccess` in all finance policies; fix/verify `Payment::scopeVisibleTo` and `OwnerPayout::scopeVisibleTo` with super-admin/Admin-role tests; **decision required for payment reversal permission** (and confirm `markPaid`/`void`/statement generation action → `approve payouts` policy mapping). **Blocked:** payment reversal route, client online payment.

**Service methods:** §A. **Policies to update:** all six finance policies (+ possibly add a `reverse` action after decision; map `statement`/`markPaid`/`void` to `approve`). **Other domain dependencies:** `Leases` (`Lease` for payment/fee/payout/deposit), `Profiles` (`OwnerProfile`/`ClientProfile` identity), `Files` (`FileItem` for proof/statement), `Property` (`ReferenceAllocator`; `property_management_agreements` for fee source), `Settings` (payout/schedule config). **External blockers:** payment gateway (none chosen — client online payment descoped); SMS UD-11 unrelated.

**Implementation order:**
1. `BranchAccess` wiring + scope reconciliation in finance policies/models with tests.
2. Read surfaces: `RentScheduleController`, `PaymentController::index/show`, `SecurityDepositController::index/show`, `ManagementFeeController::index/show`, `OwnerPayoutController::index/show` + routes/tests.
3. Write surfaces: record payment, allocate, reverse allocation, deposit movements/refund, fee calculate/void, payout approve/mark-paid/void/statement + tests.
4. Portal reads: client schedules/payments/deposit, owner payouts/statement + privacy payload tests.
5. Payment reversal after the permission decision.
6. Broadcasts, `pint --dirty`, targeted Pest run.

## I. Z.ai Single-Domain Execution Brief (W4)

```text
You are implementing the W4 FINANCE HTTP surface for Housing_4_Raajje (Laravel 13, Pest 4).

Read first:
- docs/architecture/http-backend-plan/00-PREREQUISITES-AND-GATES.md
- docs/architecture/http-backend-plan/07-HTTP-CONTRACT-STANDARDS.md
- docs/architecture/http-backend-plan/04-FINANCE-HTTP.md (this plan)
- Reference: app/Domains/Listings/Http/Controllers/ListingController.php,
  app/Domains/Listings/Policies/ListingPolicy.php, routes/workspace.php,
  tests/Feature/Listings/ListingHttpTest.php

Scope — implement ONLY the Finance HTTP layer described in 04-FINANCE-HTTP.md:
1. Wire BranchAccess into the finance policies (PaymentPolicy, RentSchedulePolicy,
   PaymentAllocationPolicy, SecurityDepositPolicy, ManagementFeePolicy,
   OwnerPayoutPolicy) on staff paths and scope staff indexes to branch. Reconcile
   Payment::scopeVisibleTo and OwnerPayout::scopeVisibleTo with BranchAccess semantics
   (the current code returns zero rows for super admins and does not exempt the
   workspace Admin role) and cover the fix with tests. Keep client/owner viewOwn paths
   identity-based and untouched.
2. Add FormRequests under app/Domains/Finance/Http/Requests/ per §D.
3. Add the controllers listed in §C under app/Domains/Finance/Http/Controllers/.
   Reuse PaymentRecorder, AllocationService, DepositService, FeeCalculator,
   PayoutCalculator, ScheduleGenerator and OwnerStatementPayload. Never write ledger
   rows directly. Map service ValidationException to 422 (let it bubble), and branch
   AuthorizationException (BR-76) stays 403. Map invalid state to 422, never 500.
   Dispatch broadcastResourceChanged on mutations.
4. Register only the PROPOSED routes in routes/workspace.php inside
   Route::middleware('module:finance')->group(...) with the exact names, methods,
   whereNumber constraints and throttles from §B. Do NOT implement
   POST /finance/payments/{payment}/reverse — the permission gate is an open decision;
   report it as blocked. Do NOT add a payments.status column or expect one.
5. Implement Inertia responses with the component names and prop shapes in §F using
   explicit shapers. Owner payouts/statement must use the exact OwnerStatementPayload
   shape and must never include tenant names or client profile ids. Client portals see
   only their own rows.
6. Add Pest v4 HTTP tests (tests/Feature/Finance/FinanceHttpTest.php) covering §G.
   Keep all existing Finance tests passing.

Constraints:
- Do not add permissions or a module row. Do not modify frontend files.
- Never invent fields/enums/service methods. If a needed service method is missing,
  stop and report it instead of writing business logic in a controller.
- Run `docker compose exec app vendor/bin/pint --dirty` and
  `docker compose exec app php artisan test tests/Feature/Finance`.

Finish with a report listing files changed/created, routes added, tests run with
pass/fail counts, blocked/open items (payment reversal permission, client online
payment), and confirmation that no out-of-scope files were modified.
```
