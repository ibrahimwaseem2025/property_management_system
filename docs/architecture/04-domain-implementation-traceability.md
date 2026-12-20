# 04 — Ten-Layer Domain Implementation Traceability

**Purpose:** trace each implemented domain from the database to the user interface and tests, so a reader can verify every claim; and show the gaps for domains that are only planned.
**Method:** every layer entry names a real path. "—" means no artefact exists at that layer in the audited tree.

---

## 1. Layer model

| Layer | Name | Typical artefacts |
|---|---|---|
| **L1** | Schema | migrations, tables, keys, indexes |
| **L2** | Domain model | Eloquent models, enums, relations, casts |
| **L3** | Domain services and rules | lifecycle services, allocators, vault, resolvers |
| **L4** | Authorization | permissions, roles, policies, module gating, middleware |
| **L5** | HTTP interface | routes, controllers, validation, Inertia responses |
| **L6** | Frontend | Vue pages and components under `resources/js/Pages` |
| **L7** | Events and broadcast | `ResourceChanged` broadcasts, activity log, domain events |
| **L8** | Seed and factory data | seeders, factories, module registry |
| **L9** | Tests | Pest feature tests and quality-gate records |
| **L10** | Documentation | existing phase logs and domain documents |

---

## 2. Traceability per implemented domain

### 2.1 Identity, authentication and access

| Layer | Evidence | Status |
|---|---|---|
| L1 | `0001_01_01_000000_create_users_table.php`, `add_two_factor_columns_to_users_table`, `create_personal_access_tokens_table`, `add_banned_at_to_users_table`, `create_permission_tables`, `create_workspace_user_table` | Implemented |
| L2 | `Users\Models\User`, `UserSetting`, `PersonalAccessToken`; `Access\Models\Role`, `Permission` | Implemented |
| L3 | Fortify actions in `app/Domains/Auth/Actions` (`CreateNewUser`, `ResetUserPassword`, `UpdateUserPassword`, `UpdateUserProfileInformation`); `WorkspaceMembership` | Implemented |
| L4 | `RoleAndPermissionSeeder`; `Gate::before` for super admin (`AGENTS.md`); `EnsureSuperAdmin`, `EnsureWorkspaceAdmin`, `EnsureTwoFactorConfirmed`, `EnsureUserIsNotBanned` | Implemented |
| L5 | `routes/web.php` auth routes, `/admin/*`; Fortify routes; `DevLoginController` (local/test only), `SocialiteController` | Implemented |
| L6 | `Pages/Auth/*` (Login, Register, TwoFactorChallenge, Forgot/Reset password, Verify email, Confirm password); `Pages/Profile.vue`, `UserProfile.vue` | Implemented |
| L7 | Notification notifications for welcome, reset, verification, ban (`app/Domains/Notifications/Notifications`) | Implemented |
| L8 | `UserSeeder`, `RoleAndPermissionSeeder`; `UserFactory` | Implemented |
| L9 | `tests/Feature/Auth/*` (Login, Registration, H4rRegistration, PasswordReset, EmailVerification, TwoFactorAuthentication, MfaEnforcement, RolesAndPermissions, Socialite, InvitationVerification) | Implemented |
| L10 | `docs/phases/phase_2/roles-and-profiles.md`, `docs/role_requirements/authentication-spec.md` (spec includes unimplemented items) | Partial |

### 2.2 Workspaces and tenancy

| Layer | Evidence | Status |
|---|---|---|
| L1 | `2019_09_15_000010_create_workspaces_table`, `create_workspace_user_table`, `create_workspace_invitations_table`, `create_modules_table`, `create_workspace_module_features_table`, workspace feature columns | Implemented |
| L2 | `Workspaces\Models\Workspace`, `WorkspaceInvitation`, `Models\Concerns\BelongsToWorkspace`; `Modules\Models\Module`, `WorkspaceModuleFeature` | Implemented |
| L3 | `Workspaces\Support\WorkspaceContext`, `WorkspaceMembership`, `InvitationEmailVerification`; `Actions\CreateWorkspace` | Implemented |
| L4 | `ResolveWorkspace`, `BindDefaultWorkspace`, `EnsureModuleEnabled` (`module:` alias); workspace-admin middleware; per-workspace module features | Implemented |
| L5 | `/w/{workspace}/*` mounting in `bootstrap/app.php`; `/app`, `/onboarding/workspace`, `/members*`, `/settings/modules*` in `routes/workspace.php`; admin workspace CRUD in `routes/web.php` | Implemented |
| L6 | `Pages/Workspaces/Picker.vue`, `Pages/Workspace/Members/Index.vue`, `Pages/Workspace/ModuleSettings.vue`, `Pages/Workspaces/Create.vue`, `Pages/Admin/Workspaces/*` | Implemented |
| L7 | `ResourceChanged` broadcasts for members/workspace module changes (`AGENTS.md`) | Implemented |
| L8 | `WorkspaceSeeder`, `ModuleSeeder`; `WorkspaceFactory` | Implemented |
| L9 | `tests/Feature/MultiWorkspaceUserTest.php`, `WorkspaceInvitationTest.php`, `tests/Feature/Workspace/*`, `tests/Feature/Admin/WorkspaceManagementTest.php` | Implemented |
| L10 | `AGENTS.md` multi-tenancy section; `docs/role_requirements/*` (specs) | Implemented for kit |

### 2.3 Branches and geography

| Layer | Evidence | Status |
|---|---|---|
| L1 | `create_branches_table`, `create_branch_user_table`, `add_workspace_id_id_anchor_to_branches_table`, `create_countries_table`, `create_atolls_table`, `create_islands_table`, `create_local_areas_table`, `create_branch_service_areas_table` | Implemented |
| L2 | `Branches\Models\Branch`, `BranchServiceArea`; `Geography\Models\Country`, `Atoll`, `Island`, `LocalArea` | Implemented |
| L3 | `Property\Services\BranchResolver` (island coverage → serving branch, candidate list, archived-branch refusal); `ReferenceAllocator` branch segment mapping (`config/properties.php`) | Implemented |
| L4 | `module:branch` gating; `manage branches` permission; branch service-area routes under the branch permissions (see route comment `routes/workspace.php`); no branch-level visibility scope | Partial (UD-01) |
| L5 | `BranchController`, `BranchServiceAreaController` in `routes/workspace.php` | Implemented |
| L6 | `Pages/Branches/Index.vue`, `Show.vue` | Implemented |
| L7 | `ResourceChanged` broadcasts for branch mutations (`docs/phases/phase_1/branches.md`) | Implemented |
| L8 | `GeographySeeder`, `BranchSeeder`, `BranchServiceAreaSeeder`; `BranchFactory`, `BranchServiceAreaFactory`, `CountryFactory`, `AtollFactory`, `IslandFactory`, `LocalAreaFactory` | Implemented |
| L9 | `tests/Feature/Branch/*`, `tests/Feature/Geography/*`, `tests/Feature/Property/BranchDerivationTest.php` | Implemented |
| L10 | `docs/phases/phase_1/branches.md`, `docs/phases/phase_01_geography/geography.md` | Implemented |

### 2.4 Identity and portal profiles (R1)

| Layer | Evidence | Status |
|---|---|---|
| L1 | `create_property_types_table`, `create_identity_registry_table`, `augment_owner_profiles`, `augment_client_profiles`, `backfill_profile_workspaces`, `backfill_identity_registry`, `finalize_profiles`, `create_client_preferences_table`, `create_client_preferred_islands_table`, `create_client_preferred_local_areas_table`, `create_client_preferred_property_types_table`, `backfill_client_preferences` | Implemented |
| L2 | `Profiles\Models\OwnerProfile`, `ClientProfile`, `IdentityRegistry`, `ClientPreference`, `Property\Enums\...`; `OwnerProfileStatus`, `ClientProfileStatus` enums | Implemented |
| L3 | `Profiles\Services\IdentityVault`, `ProfileLifecycle`, `RebuildSchema`, `ProfileBackfillValidator`, `IdentityBackfill`, `ProfileWorkspaceBackfill`, `PreferenceBackfill` | Implemented |
| L4 | `view/manage owner profiles`, `view/manage client profiles`, `view owner sensitive data`; self-service policy checks; `module:owner_profile`, `module:client_profile`; sensitive reveal writes `sensitive_access` activity entry | Implemented |
| L5 | `OwnerProfileController`, `ClientProfileController`; routes in `routes/workspace.php` (`/owners*`, `/clients*`) | Implemented |
| L6 | `Pages/Profiles/Owners/Index.vue`, `Show.vue`; `Pages/Profiles/Clients/Index.vue`, `Show.vue` | Implemented |
| L7 | `LogsActivity` on models; `ResourceChanged` broadcasts on profile mutations (`AGENTS.md`) | Implemented |
| L8 | `PropertyTypeSeeder`, `ProfileDemoSeeder`; `OwnerProfileFactory`, `ClientProfileFactory`, `IdentityRegistryFactory`, `ClientPreferenceFactory` | Implemented |
| L9 | `tests/Feature/Profiles/*` (IdentityRegistry, OwnerProfile, ClientProfile, ClientPreference, ProfileBackfill, ProfileRebuildMigration, ProfilesIsolation) | Implemented |
| L10 | `docs/phases/phase_02_profiles/profiles.md`, `PHASE-LOG.md`; `docs/database_schema/FINAL-INTEGRATED-SCHEMA.md` | Implemented |

### 2.5 Property foundation (R2)

| Layer | Evidence | Status |
|---|---|---|
| L1 | `create_workspace_sequences_table`, `create_properties_table`, `create_property_units_table`, `create_property_registrations_table`, `create_property_registration_history_table`, `create_property_ownerships_table`, `create_property_management_agreements_table`, `create_property_media_table` | Implemented |
| L2 | `Property\Models\Property`, `PropertyUnit`, `PropertyRegistration`, `PropertyRegistrationHistory`, `PropertyOwnership`, `PropertyManagementAgreement`, `PropertyMedia`, `PropertyType`, `WorkspaceSequence`; enums under `Property\Enums` | Implemented |
| L3 | `Property\Services\PropertyLifecycle`, `BranchResolver`, `ReferenceAllocator`, `AllocatedReference`; `InvalidRegistrationTransition`, `AllocationFailed` | Implemented |
| L4 | `PropertyPolicy`; permissions `view/manage/verify properties`; `module:properties`; owner self-service by matching workspace owner profile; workspace `assertBelongs` 404 pattern | Implemented |
| L5 | `PropertyRegistrationController`, `PropertyController`, `PropertyUnitController`, `PropertyMediaController`; routes `/property-registrations*`, `/properties*` in `routes/workspace.php` | Implemented |
| L6 | `Pages/Properties/Registrations/Index.vue`, `Show.vue`; `Pages/Properties/Index.vue`, `Show.vue`; entity file tree reuses `EntityFileController` | Implemented |
| L7 | `ResourceChanged` broadcasts from controllers; activity log on models; `property` and `property_registration` morph aliases | Implemented |
| L8 | `PropertyDemoSeeder`; factories for the R2 models; `property_types` seed | Implemented |
| L9 | `tests/Feature/Property/*` (lifecycle, endpoints, model, ownership, agreement, media, authorization, isolation, branch derivation, reference allocator, seeder) | Implemented |
| L10 | `docs/phases/phase_03_properties/properties.md`, `PHASE-LOG.md` | Implemented |

### 2.6 Listings and availability (R3)

| Layer | Evidence | Status |
|---|---|---|
| L1 | `create_property_listings_table`, `create_listing_status_history_table` | Implemented |
| L2 | `Listings\Models\PropertyListing`, `ListingStatusHistory`; enums `ListingPublicationStatus`, `ListingAvailabilityStatus`; exception `InvalidListingTransition` | Implemented |
| L3 | `Listings\Services\ListingLifecycle` (publish gate, suspend, withdraw, expire, `allocateReference`, history rows, search scope) | Implemented |
| L4 | `ListingPolicy` including `viewOwn`; permissions `view/manage/publish listings`; `module:listings`; morph alias `property_listing` | Implemented |
| L5 | — (no controller or route; recorded deviation R3-D2) | **Missing** |
| L6 | — (no Vue page; sidebar has no listings entry) | **Missing** |
| L7 | `LogsActivity` on listing model; no live-row endpoint | Partial |
| L8 | `ListingDemoSeeder`; `PropertyListingFactory`, `ListingStatusHistoryFactory` | Implemented |
| L9 | `tests/Feature/Listings/*` (lifecycle, availability, status history, search visibility, seeder, authorization) | Implemented |
| L10 | `docs/phases/phase_04_listings/listings.md`, `PHASE-LOG.md` | Implemented |

### 2.7 Supporting kit domains used by business flows

| Domain | L1–L10 summary | Status |
|---|---|---|
| Files | Complete kit: `file_items`, `file_shares`, `company_file_links`, `FileOwner` contract, `HasFiles`, `EntityFileController`, `Pages/Files/*`, tests `tests/Feature/File*`, `CompanyFiles/`, `EquipmentFilesTest` | Implemented; wired to Owner/Client profiles, Properties (entity files) |
| Notifications | `notifications`, `email_templates`, `mail_layouts`, `mail_settings`, MJML, template registry, inbox and preferences, digest; generic notification classes | Implemented; **not wired** to lease/payment/maintenance events because those domains do not exist |
| Chat | `conversations`, `conversation_user`, `messages`, `ChatController`, `Chat.vue`, `NewChatMessageNotification`; `CHAT_ENABLED` off by default | Implemented (generic 1:1/group); business-context extension Planned R8 |
| Settings | `app_settings`, `user_settings`, `AppSettingsController`, `SettingsController`, admin settings page | Implemented |
| Admin operations | `/admin/*` controllers and pages for monitoring, backups, storage, system info, impersonation | Implemented |

---

## 3. Traceability of assignment features to layers

| Assignment feature | L1 | L2 | L3 | L4 | L5 | L6 | L8 | L9 | Status |
|---|---|---|---|---|---|---|---|---|---|
| Login, logout, password reset, email verification | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | Implemented |
| MFA | ✓ | ✓ | Fortify | ✓ `EnsureTwoFactorConfirmed` | Fortify | TwoFactorChallenge + Profile setup | — | ✓ | Implemented |
| Role-specific registration (owner/client) | ✓ | ✓ | `CreateNewUser` | role assignment | `/register` | Register.vue | ✓ | ✓ | Implemented |
| Staff account provisioning | ✓ | ✓ | `WorkspaceMembership` | `super.admin`, `workspace.admin` | `/admin/users`, `/members` | Admin users pages, Members page | ✓ | ✓ | Implemented |
| Profile management | ✓ | ✓ | `ProfileLifecycle` | ✓ | ✓ | ✓ | ✓ | ✓ | Implemented |
| Owner property registration | ✓ | ✓ | `PropertyLifecycle` | `PropertyPolicy` owner self-service | ✓ | Registrations pages | ✓ | ✓ | Implemented |
| Staff verification queue | ✓ | ✓ | `PropertyLifecycle` | `verify properties` | ✓ | Registrations Index/Show | ✓ | ✓ | Implemented (property registrations) |
| Branch segmentation | ✓ | ✓ | `BranchResolver` | `manage branches` | ✓ | Branches pages | ✓ | ✓ | Implemented (data + branch matching); branch-level access restriction is not implemented |
| Property listing | ✓ | ✓ | `ListingLifecycle` | `ListingPolicy` | — | — | ✓ | ✓ | Partially implemented |
| Client search | ✓ | `scopeSearchable` | — | `ListingPolicy::viewOwn` | — | — | ✓ | search visibility tests | Partially implemented (model scope only) |
| Lease terms, lease contract, FR-1 | planned | planned | planned | planned | — | — | — | — | Planned R6 |
| Deposit, payment method, earnings | planned | planned | planned | planned | — | — | — | — | Planned R7 |
| Digital sign-off | planned | planned | planned | planned | — | — | — | — | Planned R6 |
| Viewing feedback / standardised metrics | planned | planned | planned | planned | — | — | — | — | Planned R5 |
| Lease timeline | planned | planned | planned | planned | — | — | — | — | Planned R6 |
| Maintenance requests | planned | planned | planned | planned | — | — | — | — | Planned R8 |
| Communication hub | generic chat ✓ | ✓ | — | policy | ✓ | Chat.vue | ✓ | ChatTest | Partially implemented (generic only; business context Planned) |
| Automated SMS/email alerts (FR-2) | email/notifications ✓ | ✓ | — | — | — | — | ✓ templates | ✓ generic tests | Planned (no lease/rent/maintenance triggers, no SMS channel) |

Legend: ✓ = artefact exists; — = none; "planned" = designed in roadmap, no code.

---

## 4. Planned domains: where they will connect

The approved schema design (`docs/database_schema/FINAL-INTEGRATED-SCHEMA.md`, `SCHEMA-RECONCILIATION.md`) and the phase logs (`docs/phases/*/PHASE-LOG.md`) define what each phase added to the layers. Summary:

| Phase | L1 tables | L2 models | L3 services | L4 permissions / module | L5–L6 surfaces | Status |
|---|---|---|---|---|---|---|
| R4 Acquisition | inquiries + history, match_runs, property_matches, applications + history | `Acquisition\*` | `InquiryLifecycle`, `MatchmakerService`, `ApplicationLifecycle` | module `acquisition`; `view/manage inquiries`, `manage matches`, `manage applications` | minimum admin/portal surfaces | Planned |
| R5 Viewings | viewings + history, feedback categories, feedback, feedback reasons | `Viewings\*` | `ViewingLifecycle`, `OwnerInsightsQuery` | `manage viewings`, `record viewing feedback` | minimum surfaces | Planned |
| R6 Leases | leases + history, parties, documents, signatures | `Leases\*` | `LeaseLifecycle`, `ContractGenerator`, `SignatureService` | module `leases`; `view/manage/approve leases` | minimum surfaces | Planned |
| R7 Finance | rent schedules, payments, allocations, deposits, deposit transactions, fees, payouts + items + history | `Finance\*` | `ScheduleGenerator`, `PaymentRecorder`, `AllocationService`, `DepositService`, `FeeCalculator`, `PayoutCalculator` | module `finance`; finance permissions | minimum surfaces | Planned |
| R8 Maintenance | maintenance requests + history, updates, costs, conversation extension, notification delivery logs | `Maintenance\*` | `MaintenanceLifecycle`, `MediatedConversationService`, `DeliveryLogger` | module `maintenance`; maintenance permissions | minimum surfaces | Planned |
| R9 Integration | none | none | none | none | cross-domain tests | Planned |

No layer for R4–R8 is marked implemented. The only cross-cutting pieces already present are the shared infrastructure: `BelongsToWorkspace`, `ReferenceAllocator` sequences, module registry, file owner contract, activity log, `ResourceChanged` broadcasts, notification infrastructure and the `conversations` table.

---

## 5. Module registry state (implemented)

`ModuleSeeder` registers these module rows: `equipment`, `equipment_category`, `branch`, `owner_profile`, `client_profile`, `properties`, `listings`. Each has a morph alias, enabled flag and capabilities (`files`, `log`). Planned modules `acquisition`, `leases`, `finance`, `maintenance` are not registered.

---

## 6. Documentation coverage per domain

| Domain | Existing docs |
|---|---|
| Kit platform | `AGENTS.md`, `README.md`, `docs/first_init_docs/architecture/*` (older, partial) |
| Branches + geography | `docs/phases/phase_1/branches.md`, `docs/phases/phase_01_geography/geography.md` + PHASE-LOGs |
| Profiles | `docs/phases/phase_02_profiles/profiles.md` + PHASE-LOG |
| Properties | `docs/phases/phase_03_properties/properties.md` + PHASE-LOG |
| Listings | `docs/phases/phase_04_listings/listings.md` + PHASE-LOG |
| Implemented R4–R9 | `docs/database_schema/FINAL-INTEGRATED-SCHEMA.md`, `SCHEMA-RECONCILIATION.md`, `docs/phases/*/PHASE-LOG.md` |
| Role requirements | `docs/role_requirements/*.md` (pre-implementation specifications) |
