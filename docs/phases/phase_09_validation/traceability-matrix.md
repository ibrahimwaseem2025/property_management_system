# traceability-matrix.md — assignment rows → implementation (Phase R9, HOUSING_4_RAAJJE)

The R9 re-baseline: every assignment row (FR/AR/BR) mapped to the tables, services and tests that implement it. **Status legend:** ✅ implemented + tested · 🟡 implemented, its UI surface belongs to the dashboard phase (the policies/permissions are the backend contract) · ⚠️ deferred with a recorded deviation. Tests are named by suite file — every one is in `tests/Feature/` unless prefixed `Unit/`.

## 1. Functional requirements (FR-01..FR-41)

| Row | Requirement (short) | Implementation | Tests | Status |
|---|---|---|---|---|
| FR-01 | Admin creates staff; registration can't | `RoleAndPermissionSeeder`, staff provisioning in `ProfileDemoSeeder`, no staff path in `CreateNewUser` | Access suite; ProfileRebuildMigrationTest | ✅ |
| FR-02 | Owner/client self-registration → users + profile | `CreateNewUser` (account_type routing), profile lifecycles | Auth suite; Profiles suite | ✅ |
| FR-03 | Email verification, login/ban | Fortify flows, `EnsureUserIsNotBanned` | Auth suite | ✅ |
| FR-04 | MFA enrolment + enforcement | Fortify 2FA, `EnsureTwoFactorConfirmed` | Auth suite | ✅ |
| FR-05 | Branches + staff assignment + manager | `branches`, `branch_user`, Branch module | Branch suite | ✅ |
| FR-06 | Branch-scoped authorization | `BranchAccess` deferred (UD-01 gated — carried D1 lineage); workspace scopes + service-level branch checks (R7-D9) | FinanceAuthorizationTest; per-phase isolation tests | 🟡 UD-01 |
| FR-07 | District/island → branch mapping | `branch_service_areas` (Phase 01), `BranchResolver` | BranchDerivationTest | ✅ |
| FR-08 | Owner profile: encrypted ID + bank, phone verify | `IdentityVault`, `owner_profiles`, `ProfileLifecycle::verifyOwner` | Profiles suite | ✅ |
| FR-09 | Client profile: demographics + preferences | `client_profiles`, `client_preferences` + preferred_* tables | Profiles suite | ✅ |
| FR-10 | Staff update contact profiles (receptionist: contact only) | Profile policies + permissions | Profiles suite | ✅ |
| FR-11 | Admin audit viewer, settings, backups | Kit admin (Operations domain), activity log | Admin suite | ✅ |
| FR-12 | Owner submits registration (all assignment fields) | `property_registrations`, `PropertyLifecycle::submit` | Property suite | ✅ |
| FR-13 | Branch derivation + verified phone tag | `BranchResolver`, `owner_verified_phone` | BranchDerivationTest | ✅ |
| FR-14 | Verification queue per branch | `PropertyLifecycle::review/approve/reject/requestChanges` | PropertyRegistrationLifecycleTest | ✅ |
| FR-15 | Images + ownership docs via kit file system | `property` FileOwner + `property_media` | Property suite | ✅ |
| FR-16 | Owner availability toggle; Rented system-set | `PropertyOperationalStatus`/unit axis; `rented` written ONLY by LeaseLifecycle (R6) | ListingLifecycle suite; LeaseLifecycleTest | ✅ |
| FR-17 | Staff creation/verification stamps | registration stamps (`created_by_user_id`, `reviewed_by_user_id`) | Property suite | ✅ |
| FR-18 | Client search (rooms, rent, area; approved+available) | Listing search surface (R3) | Listings suite | 🟡 UI in dashboard phase |
| FR-19 | Rental application with start date + term | `ApplicationLifecycle::submit` (BR-32/33) | Acquisition suite | ✅ |
| FR-20 | Application review; not-selected sweep after activation | `ApplicationLifecycle`, activation sweep (BR-35) | LeaseLifecycleTest | ✅ |
| FR-21 | Matchmaker for approved properties | `MatchmakerService`, `RunMatchmakerJob` | Acquisition suite | ✅ |
| FR-22 | Viewing lifecycle (request→schedule→complete/cancel/no-show) | `ViewingLifecycle` (ST-04, BR-42/43) | Viewings suite | ✅ |
| FR-23 | Standardised feedback: reasons + comment + owner summary | `viewing_feedback` + reason vocabulary, `recordFeedback` (BR-44) | Viewings suite | ✅ |
| FR-24 | Owner insights: counts, reasons, anonymised timeline | `OwnerInsightsQuery` (anonymised) | Viewings suite | ✅ |
| FR-25 | Lease from approved application (all terms) | `LeaseLifecycle::draftFromApplication` (BR-50/51/53) | LeaseLifecycleTest | ✅ |
| FR-26 | Lease approval by Branch Manager (four-eyes) | `LeaseLifecycle::approve` (BR-52, self-approval refused) | LeaseLifecycleTest | ✅ |
| FR-27 | Contract from frozen snapshot + hash | `ContractGenerator` + SHA-256 (BR-55) | LeaseLifecycleTest; SignatureServiceTest | ✅ |
| FR-28 | Dual signature → activation | `SignatureService`, BR-56 gate, BR-54 partial unique | LeaseLifecycleTest; SignatureServiceTest | ✅ |
| FR-29 | Lease timeline; renewal-due detection | ST-05 states + `flagRenewalReminder` + `leases:send-renewal-reminders` | LeaseLifecycleTest; RenewalReminderSchedulerTest | ✅ |
| FR-30 | Property rented on activation; anonymised ledger shortcut | activation transaction; `OwnerStatementPayload` whitelist | LeaseLifecycleTest; PayoutTest | ✅ |
| FR-31 | Charges generated; payments append-only with receipts | `ScheduleGenerator` (BR-70), `PaymentRecorder` (BR-71, NFR-D01) | ScheduleGenerationTest; PaymentLedgerTest | ✅ |
| FR-32 | Client sees own charges/payments; owner anonymised | Payment/Schedule policies `viewOwn`; OwnerStatementPayload | FinanceAuthorizationTest | 🟡 UI in dashboard phase |
| FR-33 | Owner earnings + monthly statements | `PayoutCalculator` + AR-13 statement PDF (`owner_payout` FileOwner) | PayoutTest | ✅ |
| FR-34 | Deposit tracked separately; refund workflow | `DepositService` (§17.5.6, BR-74) | DepositTest | ✅ |
| FR-35 | Client/owner submits maintenance with photos | `MaintenanceLifecycle::submit` (BR-80), `maintenance_request` FileOwner | MaintenanceLifecycleTest | 🟡 UI in dashboard phase |
| FR-36 | Staff triage/assign/update/resolve; internal vs visible | ST-07 lifecycle + BR-82 visibility | MaintenanceLifecycleTest; MaintenanceVisibilityTest | ✅ |
| FR-37 | Staff-mediated messaging client↔owner | `MediatedConversationService` (BR-84, AC-9.3) | MediatedConversationTest | 🟡 chat UI rides the kit |
| FR-38 | Automated email/SMS: renewal, payment, maintenance | 3 notifications + templates + `DeliveryLogger` (BR-85) | DeliveryLogTest; RenewalReminderSchedulerTest | ✅ (SMS: UD-11 pending, R8-D6) |
| FR-39 | Receptionist inquiry log + routing | `InquiryLifecycle` (R4) | Acquisition suite | ✅ |
| FR-40 | Branch reports: occupancy, finance, staff performance | Not built — the dashboard phase (the R7/R8 ledger + policy surfaces are its contract) | — | ⚠️ dashboard phase |
| FR-41 | Admin master data (districts, feedback reasons, settings) | Kit admin + `ViewingFeedbackCategorySeeder` + app settings | Seeders; SettingsTest | ✅ |

## 2. Architecture requirements (AR-01..AR-37)

| Row | Requirement (short) | Implementation | Verification | Status |
|---|---|---|---|---|
| AR-01..03 | Laravel kit, Postgres+Redis, Inertia SPA | The kit as shipped (AGENTS.md) | full gate set | ✅ |
| AR-04 | Row-level multi-tenancy (workspace_id everywhere) | `BelongsToWorkspace` + composite anchors | AnchorCoverageTest | ✅ |
| AR-05..07 | Spatie teams, role matrix, account types | `RoleAndPermissionSeeder`, `WorkspaceMembership` | Access suite; per-phase authorization tests | ✅ |
| AR-08 | IdentityVault encryption + blind index | `IdentityVault` | Profiles suite | ✅ |
| AR-09 | Availability never auto-changed by maintenance | BR-83 documented; no writer exists | R8 phase doc | ✅ (documented) |
| AR-11..12 | Append-only audit history per lifecycle | `*_status_history` × 7 + activity log | OrphanCheckTest; per-suite | ✅ |
| AR-13 | Owner statements anonymised (no tenant name) | `OwnerStatementPayload` whitelist | PayoutTest | ✅ |
| AR-16 | No private owner↔client chat | BR-84 gate in `ChatController::store` + `MediatedConversationService` | MediatedConversationTest | ✅ |
| AR-26/27 | Maintenance handled by property's branch; notifications | BR-81 branch derivation + submission notify | MaintenanceLifecycleTest | ✅ |
| AR-29 | Reminder dedupe keys | `renewal_reminder_sent_at` + delivery logs | RenewalReminderSchedulerTest | ✅ |
| AR-30/34 | Branch reports scoped; receptionist no finance | Role matrix | FinanceAuthorizationTest | 🟡 (reports = dashboard phase) |
| AR-32 | Inquiry routing | `InquiryLifecycle::assign/convert` | Acquisition suite | ✅ |
| AR-36/37 | PG 17 features; SQLite test driver | driver-guarded migrations (CHECK-as-trigger R2-D5, CONCURRENTLY index builds) | PartialUniqueIntegrityTest (sqlite) | ✅ (dual-engine text identical) |
| AR-10/13..15, 17..25, 28, 31..33, 35 | Security headers, masking, quota, backups, uploads, live updates… | Kit infrastructure as shipped (unchanged) | kit suites (252 Vitest + Pest) | ✅ |

## 3. Business rules (BR-01..BR-87) — the R2..R8 rows

| Rule | Implementation | Test |
|---|---|---|
| BR-14 | Phone-verified submission gate | PropertyRegistrationLifecycleTest |
| BR-20/07 | Branch derivation via coverage; archived branch blocked | BranchDerivationTest |
| BR-28 | Branch reports scoped (viewer's branches) | reports phase (carried) |
| BR-32/33 | Application lockdown (max open per client; one per client+listing) | Acquisition suite |
| BR-35 | Not-selected sweep on activation | LeaseLifecycleTest |
| BR-42/43/44 | Escort window; no-show not held; feedback minimum | Viewings suite |
| BR-46 | Feedback chart minimum | OwnerInsightsQuery (anonymised aggregates) |
| BR-50..59 | Lease draft/approve/freeze/version/activate gates; termination; renewal chain | LeaseLifecycleTest; SignatureServiceTest |
| BR-54 | One live lease per unit (partial unique, dual-engine) | LeaseLifecycleTest; PartialUniqueIntegrityTest |
| BR-70..73 | Charge generation; append-only payments; allocation caps; derived settlement | ScheduleGenerationTest; PaymentLedgerTest; AllocationTest |
| BR-74 | Deposit discipline + refund approval | DepositTest |
| BR-75 | Agreement-driven fee (no universal commission, U5) | ManagementFeeTest; walkthrough |
| BR-76/77 | Finance permission matrix; branch-scoped ledger | FinanceAuthorizationTest |
| BR-80..83 | Maintenance submission gates; branch handling; update visibility; no auto availability | MaintenanceLifecycleTest; MaintenanceVisibilityTest |
| BR-84 | Mediated conversations (staff always included; no private DM) | MediatedConversationTest |
| BR-85 | Notification events + reminder dedupe | DeliveryLogTest; RenewalReminderSchedulerTest |
| BR-86 | State transitions + financial changes audited | walkthrough (activity-log invariant) |
| BR-87 | Branch reports show only viewer's branches | reports phase (carried) |
| BR-01..13, 15..19, 21..27, 29..31, 36..41, 45, 47..49, 60..69 | Phase-01/R1–R2 rows (identity, geography, property) + the leases vocabulary rows | Property/Profiles/Branch/Leases suites |

## 4. Acceptance criteria (AC-7.x, AC-8.x, AC-9.x)

| AC | Proven by |
|---|---|
| AC-7.1 lease records executing staff/date/term/rent/deposit/advance/method | LeaseLifecycleTest |
| AC-7.2 activation only after both signatures on the current version | LeaseLifecycleTest; SignatureServiceTest |
| AC-7.3 property shows rented + anonymised ledger shortcut | LeaseLifecycleTest; OwnerStatementPayload (PayoutTest) |
| AC-7.4 second live lease impossible | BR-54 partial unique (PartialUniqueIntegrityTest) |
| AC-8.1 client sees own charges/payments | FinanceAuthorizationTest (viewOwn) |
| AC-8.2 owner earnings = receipts − fee, statement downloadable | PayoutTest (reconciliation + AR-13 file) |
| AC-8.3 deposit excluded from earnings, refund only with approval | DepositTest |
| AC-9.1 active-lease client submits + tracks; branch staff + owner notified | MaintenanceLifecycleTest (BR-81 notify) |
| AC-9.2 renewal reminders go out once per threshold | RenewalReminderSchedulerTest (dedupe) |
| AC-9.3 owner and client cannot start a private direct chat | MediatedConversationTest (the store 422) |
| AC-9.x full-chain proof | IntegratedWalkthroughTest (R1→R8 in one walk) |
