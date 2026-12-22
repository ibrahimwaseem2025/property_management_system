# Complete System Architecture

**Repository:** `ibrahimwaseem2025/property_management_system` (branch `main`, commit `5de2d373a5ccba612fc64847f4526d3980e5e9d5`)
**Document status:** Evidence-based architectural reference derived from the actual source tree and the project's own documentation.
**Evidence conventions used in this document:**

| Marker | Meaning |
| --- | --- |
| *(implemented)* | Verified in source code: migrations, models, controllers, routes and/or tests exist and are wired together. |
| *(partial)* | Some layers exist but the feature is not complete end-to-end. |
| *(proposed)* | Target-state component. Not present in the code; derived from the project's own extension documentation (`docs/adding-a-workspace-entity.md`, `AGENTS.md`) or listed as an explicit recommendation by this document. Never presented as existing functionality. |

---

## 1. Document Overview

This document is the single, standalone architectural reference for the system shipped in this repository. It describes the complete intended platform — infrastructure, backend, database, multi-tenancy, authorization, frontend, real-time behaviour, operations and security — and separates three things that are easy to conflate:

1. **What is implemented and verified today** (the code in `app/`, `database/`, `routes/`, `resources/`).
2. **What the platform's own documentation declares as the intended way to extend it** (`AGENTS.md`, `docs/*.md`, seeders, config comments).
3. **What is only a recommendation of this document** (clearly marked *(proposed)*).

The document is written for a developer who has never seen this repository. Every architectural claim is backed by a file path; the full evidence index is in Section 31.

**One finding must be stated up front, because it shapes the entire document:** the repository is *named* `property_management_system`, but its contents are a **generic, modular, multi-workspace Laravel application platform** (the upstream project identifies itself in `composer.json` as `ekstremedia/laravel-starter-kit`, "Opinionated Laravel starter kit with Inertia, Vue, Tailwind, PrimeVue, auth, roles, settings, i18n, and Docker"). There are **no** database tables, models, routes, permissions or workflows for real-estate properties, units, leases, tenants-as-renters, rent, payments, branches or districts. The project's own audit documents (`docs/architecture/system-flow.md`, `docs/architecture/database-schema.md`) state the same conclusion. This document therefore describes the system that actually exists, maps the user-facing concepts that *do* exist (workspaces, members, modules, files, chat, notifications) onto the platform, and — in Section 28.3 — describes how a *property* domain would be added using the platform's own documented extension path, marked *(proposed)* throughout. No property tables, relationships, permissions or workflows have been invented anywhere in this document.

---

## 2. Project Vision and Scope

### 2.1 What the platform is (evidence-based)

Reconstructed from `README.md`, `AGENTS.md`, `docs/`, the `.env.example` feature flags and the seeder set, the intended system is:

> A **single-database, multi-workspace application platform** on Laravel 13 + Inertia/Vue 3, in which:
> - **Users** register, verify their email, and are placed into one or more **Workspaces** (either a shared default workspace or one they create themselves, controlled by `WORKSPACES_REGISTRATION_MODE`).
> - Each **Workspace** is a row-level tenant: every workspace-scoped table carries `workspace_id`, enforced automatically by a global Eloquent scope, and every user holds **per-workspace roles** (Spatie Permission teams).
> - **Domain modules** (today: Files, Chat, Equipment, Equipment categories) can be switched on or off at **three levels** — platform (`app_settings`/`modules.enabled`), workspace (`workspaces.*` columns and `workspace_module_features`), and user (`user_settings`) — by a super administrator or a workspace admin.
> - A **platform super administrator** (`users.is_super_admin`) manages users, workspaces, roles, permissions, modules, SMTP, email templates, storage, backups, monitoring and system health from `/admin/*`.
> - The platform is production-ready out of the box: Dockerised, queued (Horizon), real-time (Reverb + Echo live-update broadcasts), observable (Pulse, Sentry, activity log, log-viewer), backed up (Spatie Backup) and tested (Pest + Vitest + Larastan + Pint + GitHub Actions CI).

### 2.2 What the platform is not (as of this commit)

- Not a real-estate / rental management application. No properties, units, leases, renters, rent schedules, invoices, payments or maintenance requests exist in any layer. *(verified absent: `database/migrations/`, `app/Domains/`, `routes/`, seeders)*
- Not a branch/district organisation model. `workspaces` are generic tenants; `docs/architecture/system-flow.md` explicitly warns that "Workspaces are generic tenants and must not be inferred as branches".
- No public client-facing marketplace, search or application workflow. All surfaces are behind `auth` + `verified`.

### 2.3 Scope of this document

Everything under the repository except third-party dependency trees (`vendor/`, `node_modules/`) and build output. The upstream starter-kit heritage is treated as a first-class architectural fact because it explains many naming decisions (`Tenant` → `Workspace` morph-map history, "company files" vocabulary, Equipment as a demo module).

---

## 3. Architecture Principles

These principles are explicitly stated or consistently demonstrated in `AGENTS.md`, `config/` comments and the code:

1. **Domain-module organisation.** Backend code lives in `app/Domains/<Domain>/{Models,Http,Services,Policies,Events,Jobs,Console,Providers}`; only framework glue lives at the `App\` root. Namespaces mirror paths (`App\Domains\Files\Services\StorageUsageService`).
2. **Row-level multi-tenancy by default.** One database, one schema; isolation is a `workspace_id` column plus a global scope (`BelongsToWorkspace`) that filters reads and stamps writes. It is impossible to "forget" a tenant filter by accident (Section 12).
3. **Inertia-first SPA.** Laravel owns routing, auth and controllers; Vue renders pages from `resources/js/Pages/**` resolved by name. There is no separate REST/GraphQL API for page data; JSON endpoints exist only for chat, live-row patches and file details.
4. **Feature flags at three levels** (platform → workspace → user), resolved identically on the backend (middleware/controllers) and the frontend (shared Inertia props) (Section 17).
5. **Everything is live by default, and everything degrades gracefully.** Mutations broadcast lightweight `ResourceChanged` pings over Reverb; pages subscribe via a systemic fallback composable and refresh without full reloads. If Reverb or Horizon is down, the app still works (Section 19).
6. **Performance posture is explicit:** PostgreSQL trigram (pg_trgm GIN) indexes for `ILIKE` search, Redis for cache/session/queue/permission cache, per-page code-splitting and lazy heavy libraries on the frontend (Section 5.4, Section 15.6).
7. **Security before convenience:** `is_super_admin` is deliberately *not* mass-assignable; impersonation is super-admin-only and super-admins can never be impersonated; PII (email) is excluded from Scout search indexes; security headers and request IDs are prepended to every response.
8. **Generic, rebrandable core.** Business-domain nouns are kept out of the core (`AGENTS.md`: "Keep behavior generic"); new entities are added through the `make:module` scaffolder following the Equipment reference implementation.

---

## 4. Implementation Status: Current Versus Intended

Evidence-based inventory of every major component. "Verified" means the full chain (migration → model → route → controller → frontend page and/or test) was inspected.

| Component | Status | Evidence highlights |
| --- | --- | --- |
| Authentication (login, register, email verification, password reset/confirm, TOTP 2FA + recovery codes) | Implemented and verified | `app/Domains/Auth/` (Fortify actions, responses), `FortifyServiceProvider`, `tests/Feature/Auth/*` |
| OAuth sign-in (Google, GitHub) | Implemented and verified | `app/Domains/Auth/Http/Controllers/SocialiteController.php`, `config/socialite.php`, shared props `oauth.providers` |
| Ban enforcement + super-admin gate + platform capability grants | Implemented and verified | `EnsureUserIsNotBanned`, `EnsureSuperAdmin`, `Gate::before` in `AppServiceProvider`, `users.platform_permissions`, `tests/Feature/Admin/GateTest.php` |
| User management (admin CRUD, verify/unverify, ban/unban, quota, role assignment, bulk email, 2FA reset, impersonation) | Implemented and verified | `app/Domains/Users/Http/Controllers/UserController.php`, `routes/web.php` (admin group), `tests/Feature/Admin/UserManagement*` |
| Workspaces (creation, onboarding, membership, invitations, picker, landing) | Implemented and verified | `app/Domains/Workspaces/`, `routes/web.php` (`/app`, `/onboarding/workspace`, `/invitations/{token}`), `tests/Feature/Admin/WorkspaceManagementTest.php` |
| Row-level tenant isolation + per-workspace roles (Spatie teams) | Implemented and verified | `BelongsToWorkspace`, `WorkspaceContext`, `ResolveWorkspace`, `BindDefaultWorkspace`, `config/permission.php` (teams), `tests/Feature/Admin/SuperAdminScopeTest.php` |
| Roles & permissions admin (CRUD, per-workspace role templates) | Implemented and verified | `app/Domains/Access/`, `RoleAndPermissionSeeder`, admin routes `roles`/`permissions` |
| Personal files (upload, folders, trash/restore/purge, bulk move/delete/zip, download, text preview) | Implemented and verified | `routes/workspace.php` (`/files/*`), `FileItemController`, `FileTrashController`, `tests/Feature/` file suites |
| Company (workspace-shared) files with personal→company links | Implemented and verified | `CompanyFileController`, `company_file_links` migration, `CompanyFilesTest` |
| File sharing to outsiders (token links, password + expiry, signed quick links, view counting) | Implemented and verified | `FileShareController`, `PublicShareController`, `file_shares` migration, public routes `/share/*` |
| Entity-owned file trees (`FileOwner` contract + `EntityFileController`) | Implemented and verified | `app/Domains/Files/Contracts/FileOwner.php`, `EntityFileController`, `OwnerResolver`, `EntityFiles.vue` |
| Storage quota system (per-user override → owner-type default → app default; usage dashboards; snapshots) | Implemented and verified | `StorageUsageService`, `EnsureStorageAvailable`, `storage_snapshots` migration, `/admin/storage` |
| Media pipeline (image conversions, video poster + H.264 transcode via ffmpeg, PDF/Office → image via Gotenberg, metadata extraction) | Implemented and verified | `Files/Jobs/*`, `FileMetadataExtractor`, Dockerfile (ffmpeg/Imagick/poppler), `docker-compose.yml` (gotenberg) |
| Equipment module (reference file-owning entity: CRUD, bulk ops, trash, cover image, export, category relation) | Implemented and verified | `app/Domains/Equipment/`, `module:equipment` middleware group, `EquipmentSeeder`, `tests/Feature/Equipment*` |
| Equipment categories module (reference lean module) | Implemented and verified | `app/Domains/EquipmentCategory/`, `module:equipment_category` group |
| Module registry + per-workspace feature overrides + `make:module` scaffolder | Implemented and verified | `app/Domains/Modules/`, `ModuleSeeder`, `modules`/`workspace_module_features` migrations, `ModuleController::purge` |
| Chat (1:1 + group, attachments, optional message encryption, read state, unread badges) | Implemented and verified | `app/Domains/Chat/`, `routes/web.php` chat group, `tests/Feature/ChatTest.php` |
| Notifications (database + MJML email, template registry, per-locale editable copy, digest, preferences) | Implemented and verified | `app/Domains/Notifications/`, `config/mail-templates.php`, `email_templates`/`mail_layouts`/`mail_settings` migrations |
| Live-update broadcasting (`ResourceChanged` pattern, surgical `useLiveList`, systemic page fallback) | Implemented and verified | `app/Support/Events/ResourceChanged.php`, `BroadcastsResourceChanges` trait, `resources/js/composables/useLive*`, `routes/channels.php` |
| Platform admin (overview, monitoring, system info, health pings, backups run/clean/download/restore, storage dashboard, settings) | Implemented and verified | `app/Domains/Operations/`, `app/Domains/Settings/`, admin route group |
| App settings singleton (site up, registration, login, announcements, quotas, upload caps) with Redis cache | Implemented and verified | `app/Domains/Settings/Models/AppSetting.php`, `EnforceAppSettings` middleware |
| User settings (JSONB `user_settings.settings` with typed defaults) | Implemented and verified | `app/Domains/Users/Models/UserSetting.php`, `user_settings` migration |
| Localization (en + no, frontend vue-i18n + backend `lang/`, per-user locale) | Implemented and verified | `resources/js/i18n/{en,no}.ts`, `lang/{en,no}/`, `SetLocaleFromUser` |
| Impersonation (super-admin takes over a user, leave route inside session) | Implemented and verified | `ImpersonateController`, `lab404/laravel-impersonate`, `config/laravel-impersonate.php` |
| SSR (Inertia) and PWA | Implemented but **disabled by default** (opt-in) | `resources/js/ssr.ts`, `vite.config.ts`, `config/pwa.php`, `INERTIA_SSR_ENABLED` / `VITE_PWA_ENABLED` |
| Sanctum personal access tokens (self-service) | Implemented and verified | `PersonalAccessTokenController`, `/settings/tokens` pages |
| Search | Partial | Scout is installed with `SCOUT_DRIVER=database` (`.env.example`) / `collection` (config default); only `User` implements `Searchable` (name-only, email excluded). Chat user search and admin searches use `ILIKE` + pg_trgm indexes. |
| **Property / unit / lease / rent / payment / maintenance domain** | **Not found** | No migrations, models, routes, permissions or pages exist. |
| **Branch / district / site hierarchy** | **Not found** | No such tables or foreign keys. |
| **Client-facing property search / viewing requests / applications** | **Not found** | No such routes or pages. |

---

## 5. Technology Stack

### 5.1 Backend

| Layer | Technology | Version constraint | Evidence |
| --- | --- | --- | --- |
| Runtime | PHP | `^8.5` | `composer.json` |
| Framework | Laravel | `^13.0` | `composer.json`, README badge |
| Auth (headless) | Laravel Fortify | `^1.36` | `config/fortify.php`, `app/Domains/Auth/` |
| API tokens | Laravel Sanctum | `^4.3` | `personal_access_tokens` migration |
| OAuth | Laravel Socialite (google, github) | `^5` | `SocialiteController` |
| RBAC | Spatie laravel-permission (**teams enabled**) | `^8.0` | `config/permission.php`, permission tables migration |
| Media | Spatie laravel-medialibrary | `^11.0` | `media` migration, `InteractsWithMedia` on `User`/`FileItem` |
| Audit | Spatie laravel-activitylog | `^5.0` | `activity_log` migration, `LogsActivity` on `User`/`FileItem` |
| Backups | Spatie laravel-backup | `^10.2` | `config/backup.php`, `/admin/backups` |
| Export | Spatie simple-excel | `^3.9` | equipment/category export endpoints |
| Queues | Laravel Horizon (Redis) | `^5.45` | `config/horizon.php`, `HorizonServiceProvider`, supervisor config |
| WebSockets | Laravel Reverb (+ pusher-php-server) | `^1.10` | `config/reverb.php`, supervisor, `routes/channels.php` |
| Monitoring | Laravel Pulse | `^1.7` | `pulse` migrations, `/admin/monitoring` |
| Errors | Sentry | `^4.25` | `bootstrap/app.php` exception integration, `config/sentry.php` |
| Logs UI | opcodesio log-viewer | `^3.24` | `/admin/monitoring` embed |
| Impersonation | lab404 laravel-impersonate | `^1.7` | `ImpersonateController` |
| Video/Doc processing | pbmedia/laravel-ffmpeg, Gotenberg (container) | — | Dockerfile, `docker-compose.yml` |
| Search | Laravel Scout (driver: `database`/`collection`) | `^11.1` | `config/scout.php` |
| Full-text-ish search | PostgreSQL `pg_trgm` GIN indexes + `ILIKE` | — | `2026_05_30_060000_add_performance_indexes.php` |

### 5.2 Frontend

| Layer | Technology | Evidence |
| --- | --- | --- |
| SPA framework | Vue 3.5 + TypeScript 6 | `package.json`, `tsconfig.json` |
| Page transport | Inertia.js v3 (`@inertiajs/vue3`), SSR-ready, history encryption on | `resources/js/app.ts`, `config/inertia.php` |
| State | Pinia 3 (+ persistedstate plugin, opt-in per store) | `resources/js/stores/notifications.ts` |
| UI kit | PrimeVue 4 (Aura preset; only `DataTable`, `MultiSelect`, `ConfirmDialog`, `Password`) + in-house **Command** design system | `resources/js/Components/Command/*`, `resources/css/tokens.css` |
| Styling | Tailwind CSS v4 (layout utilities only; colors via CSS-var tokens) | `vite.config.ts`, `AGENTS.md` |
| i18n | vue-i18n 11 (en, no) | `resources/js/i18n/` |
| Charts | ApexCharts (lazy, via `LazyChart.vue`) | admin overview |
| Maps / markdown / sanitisation | Leaflet, markdown-it, DOMPurify (lazy-loaded) | file previews, chat |
| Real-time client | Laravel Echo 2 + pusher-js (Reverb transport) | `resources/js/bootstrap.ts` |
| Build | Vite 8, laravel-vite-plugin, manualChunks vendor splitting, vite-plugin-pwa (opt-in) | `vite.config.ts` |
| Tests | Vitest 4 + happy-dom + @vue/test-utils | `tests/frontend/` |

### 5.3 Data and infrastructure

| Layer | Technology | Evidence |
| --- | --- | --- |
| Database | PostgreSQL 17 (`pgsql` default; SQLite in-memory for tests) | `docker-compose.yml`, `phpunit.xml`, `config/database.php` |
| Cache / sessions / queue / permissions cache | Redis 7 | `.env.example` defaults, `config/cache.php`, `config/session.php`, `config/queue.php` |
| Web | nginx (bundled in app image; gzip, immutable `/build/assets`, `Service-Worker-Allowed` header) | `docker/nginx.conf` |
| PHP serving | php-fpm 8.5 with OPcache tuned; upload_max_filesize 500M | Dockerfile |
| Process supervision | supervisor (php-fpm, nginx, horizon, reverb, schedule:work, optional inertia-ssr) | `docker/supervisord.conf` |
| Document conversion | Gotenberg 8 container | `docker-compose.yml` |
| Mail capture (dev) | Mailpit | `docker-compose.yml` |
| CI | GitHub Actions (`tests.yml`: Pint, Larastan, Pest on SQLite, vue-tsc, Vitest) + Dependabot + Husky pre-commit | `.github/` |
| Static analysis | Larastan 3 / PHPStan level 5 | `phpstan.neon` |
| Formatting | Laravel Pint | `Makefile` |

### 5.4 Performance-relevant stack decisions (why each exists)

- **Redis for everything ephemeral** — `AppSetting::current()` is read on every request and cached forever in Redis (busted on save); the admin users-list uses a Redis version counter for cache busting (`User::USERS_LIST_VERSION_KEY`); Spatie's permission cache also lives on Redis so per-request team-id switches stay cheap.
- **pg_trgm GIN indexes** — every user-facing search is `ILIKE '%term%'`; the migration `2026_05_30_060000_add_performance_indexes.php` creates trigram indexes on `equipment.name/serial`, `equipment_categories.name`, `users.first_name/last_name/email`, `file_items.name`, `workspaces.name/slug`, plus a unique index on `user_settings.user_id`, a partial index for the unread-notification badge, `workspace_id+deleted_at` composite indexes for trash queries and an `activity_log.created_at` index. These indexes are **driver-guarded** (PostgreSQL only, `CONCURRENTLY`, `$withinTransaction = false`) because tests run on SQLite.
- **Frontend splitting** — pages are lazy `import.meta.glob` chunks; `manualChunks` pins `vendor-vue`, `vendor-inertia`, `vendor-primevue`, `vendor-i18n`; ApexCharts/Leaflet/markdown-it load dynamically.

---

## 6. High-Level System Architecture

### Diagram 1 — Overall system architecture

```mermaid
flowchart TD
    subgraph Client["Browser (Vue 3 SPA)"]
        UI["Inertia pages<br/>resources/js/Pages/**"]
        Echo["Laravel Echo client<br/>(WebSocket subscriber)"]
        Pinia["Pinia stores +<br/>module composables"]
    end

    UI -->|"HTTPS (Inertia XHR /<br/>form submissions)"| Nginx
    Echo -.->|"wss :8080"| Reverb

    Nginx["nginx<br/>(static /build assets,<br/>gzip, SW header)"] --> FPM["php-fpm 8.5<br/>(OPcache)"]

    subgraph Laravel["Laravel 13 application"]
        MW["Global middleware chain:<br/>RequestId, SecurityHeaders, web group,<br/>SetLocaleFromUser, HandleInertiaRequests,<br/>EnsureUserIsNotBanned, EnforceAppSettings"]
        RT["Router<br/>routes/web.php (central + admin)<br/>routes/workspace.php (/w/{workspace}/* or root)"]
        AUTHM["AuthN/AuthZ:<br/>Fortify session auth, EnsureSuperAdmin,<br/>workspace.admin, role/permission, module:*"]
        CTRL["Controllers (per domain)"]
        SVCS["Services / Actions / Registries<br/>ModuleRegistry, StorageUsageService,<br/>MjmlCompiler, OwnerResolver"]
        MODELS["Eloquent models<br/>app/Domains/*/Models"]
        EVENTS["Broadcast events<br/>ResourceChanged, MessageSent, ..."]
        NOTIF["Notifications<br/>(database + MJML mail)"]
    end

    FPM --> MW --> RT --> AUTHM --> CTRL --> SVCS --> MODELS

    subgraph DataLayer["Data layer"]
        PG[("PostgreSQL 17<br/>single schema,<br/>workspace_id row isolation")]
        REDIS[("Redis 7<br/>cache, sessions,<br/>queues, permission cache")]
    end

    MODELS --> PG
    MW --> REDIS

    subgraph Async["Async / real-time"]
        HORIZON["Horizon queue workers"]
        REVERB["Reverb WebSocket server"]
        SCHED["schedule:work"]
    end

    CTRL -->|"dispatch jobs /<br/>broadcast events"| HORIZON
    EVENTS --> HORIZON
    HORIZON --> REVERB
    HORIZON --> MEDIA["Media pipeline:<br/>ffmpeg, Imagick,<br/>Gotenberg (doc→image)"]
    NOTIF --> MAIL["SMTP / Mailpit"]
    SCHED --> CRON["PurgeTrashedFileItems,<br/>SnapshotStorageUsage,<br/>SendNotificationDigest,<br/>spatie backup"]
    REVERB --> Echo

    subgraph Integrations["External"]
        OAUTH["Google / GitHub OAuth"]
        SENTRY["Sentry"]
    end

    RT --> OAUTH
    MW -.-> SENTRY
```

**Reading the diagram.** A browser request enters nginx, is served by php-fpm, passes the global middleware chain, is routed (central `/...`, workspace `/w/{slug}/...` or single-tenant root, or admin `/admin/...`), is authenticated and authorized, then handled by a domain controller that coordinates services and Eloquent models against PostgreSQL/Redis. Mutations additionally dispatch queued broadcasts (`ResourceChanged`) that Horizon pushes through Reverb back to other browsers' Echo clients. Media-heavy work (previews, transcodes, document rasterising) runs exclusively on the queue.

---

## 7. Infrastructure Architecture

### 7.1 Container topology

`docker-compose.yml` defines five services:

| Service | Image | Role |
| --- | --- | --- |
| `app` | Built from `Dockerfile` (php:8.5-fpm + nginx + supervisor + Node 22) | Serves the whole app: nginx on port 80, Vite dev/HMR on `VITE_HOST_PORT`, Reverb on 8080. Bind-mounts the project; `vendor/` and `node_modules/` live in named volumes to avoid slow bind-mount IO. |
| `postgres` | postgres:17-alpine | Single shared database (e.g. `starter`). Health-checked with `pg_isready`. |
| `redis` | redis:7-alpine | Cache, sessions, queue backend, Spatie permission cache. |
| `mailpit` | axllent/mailpit | Dev mail capture UI on 8126. |
| `gotenberg` | gotenberg/gotenberg:8 | Headless LibreOffice/Chromium document → PDF/image conversion for file previews. |

`docker/supervisord.conf` supervises inside the `app` container: php-fpm, nginx, `php artisan horizon`, `php artisan reverb:start`, `php artisan schedule:work`, and an `inertia-ssr` program with `autostart=false` (started manually when SSR is enabled).

### 7.2 Runtime configuration (PHP image)

- Extensions: pdo_pgsql, pgsql, mbstring, exif, pcntl, bcmath, gd (jpeg/webp/freetype), zip, redis (pecl), imagick (pecl).
- Binary tools: ffmpeg, poppler-utils, exiftool, ImageMagick — the file-preview pipeline.
- `upload_max_filesize=500M` / `post_max_size=550M` / `memory_limit=768M` (kept just below nginx `client_max_body_size`).
- OPcache enabled with `validate_timestamps=1` in dev; production guidance is `validate_timestamps=0` + config/route/view caching (done by the entrypoint when `APP_ENV=production`, per `AGENTS.md`).

### 7.3 Deployment architecture (Section 27 preview)

The supported deployment is a single Docker host (or compose-compatible host) terminating TLS upstream: `bootstrap/app.php` calls `$middleware->trustProxies(at: '*')` precisely because "the bundled nginx serves plain HTTP and TLS is terminated upstream". Absolute URLs are forced from `APP_URL` (`URL::forceRootUrl` in `AppServiceProvider`) because the bundled `fastcgi_params` forward `$host` without a port. There is no Kubernetes/IaC in the repository.

### 7.4 Development environment

- `make build` creates `.env`, builds the image, starts the stack, migrates + seeds; seeded admin `admin@example.test / password`; optional `DEV_EASY_LOGIN_ENABLED=true` one-click dev login (`DevLoginController`, local/test only).
- `composer dev` runs `php artisan serve` + queue listener + Pail + `npm run dev` concurrently (non-Docker path).
- `make test-all` = Pint + Larastan + Pest (parallel) + `vue-tsc` + Vitest; Husky `lint-staged` runs Pint/PHPStan/typecheck on staged files inside the container.
- Dangerous targets (`destroy`, `fresh`, `rebuild`) refuse to run unless `APP_ENV=local` (`_require-local` guard in the Makefile).

---

## 8. Backend Architecture

### 8.1 Application structure

```
app/
├── Domains/                     # domain modules (namespace mirrors path)
│   ├── Access/                  # Role, Permission, EnsureSuperAdmin, EnsureWorkspaceAdmin, role/permission admin
│   ├── Auth/                    # Fortify actions (CreateNewUser, password rules/reset), Login/Register/2FA responses,
│   │                            #   Socialite, DevLoginController, FortifyServiceProvider
│   ├── Chat/                    # Conversation, Message, ChatController, MessageSent, EnsureChatEnabled
│   ├── Equipment/               # Equipment model + controller + dashboard widget (reference FileOwner entity)
│   ├── EquipmentCategory/       # EquipmentCategory model + controller (reference lean module)
│   ├── Files/                   # FileItem, FileShare, CompanyFileLink, FileOwner contract, HasFiles/HasFileQuota,
│   │                            #   OwnerResolver, policies, resources, jobs (previews/metadata), services, console (purge/snapshot)
│   ├── Modules/                 # Module, WorkspaceModuleFeature, ModuleRegistry, DashboardWidgetRegistry,
│   │                            #   EnsureModuleEnabled, make:module scaffolder
│   ├── Notifications/           # EmailTemplate, MailLayout, MailSetting, TemplateMail, MJML compiler, notifications,
│   │                            #   mail/notification/preference controllers, RecompileEmailTemplatesJob, providers
│   ├── Operations/              # Overview/Monitoring/System/Health/Backup/Storage/Impersonate/Home controllers,
│   │                            #   Activity model, HorizonServiceProvider, PingEvent/PingJob, DoctorCommand
│   ├── Settings/                # AppSetting (Redis-cached singleton), settings controllers, EnforceAppSettings
│   ├── Users/                   # User, UserSetting, PersonalAccessToken, profile/avatar/token controllers,
│   │                            #   admin console commands (create, export, grant role, super-admin, anonymize, reset password)
│   └── Workspaces/              # Workspace, WorkspaceInvitation, BelongsToWorkspace concern, WorkspaceContext,
│                                #   WorkspaceMembership, ResolveWorkspace/BindDefaultWorkspace, workspace controllers
├── Http/
│   ├── Middleware/              # HandleInertiaRequests, SecurityHeaders, RequestId, SetLocaleFromUser, EnsureUserIsNotBanned
│   ├── Requests/Admin/          # StoreUserRequest, UpdateUserRequest (the two Form Requests in the app)
│   └── Controllers/Controller.php   # base controller
├── Providers/AppServiceProvider.php # morph map, gates, URL forcing, health hooks
└── Support/                     # BroadcastsResourceChanges trait, ResourceChanged event
```

Global infra deliberately stays at the `App\` root; everything business-shaped lives in a domain. Artisan commands under `app/Domains/*/Console` are auto-discovered by `bootstrap/app.php` (`->withCommands([__DIR__.'/../app/Domains'])`).

### 8.2 Request lifecycle and middleware

Registered in `bootstrap/app.php`:

1. **Prepended globally (before route matching):** `RequestId` (correlation id, also shared to the frontend), `SecurityHeaders` (runs before routing so 404s/redirects get headers too).
2. **Trusted proxies:** `trustProxies(at: '*')` with X-Forwarded-* headers, so HTTPS termination upstream yields correct `isSecure()`, HSTS and Secure cookies.
3. **`web` group append:** `SetLocaleFromUser` (per-user locale from `user_settings`), `HandleInertiaRequests` (shared props), `EnsureUserIsNotBanned` (banned users are blocked with a reason), `EnforceAppSettings` (site-up/registration/login gates, maintenance redirect).
4. **Middleware aliases:** `role`, `permission`, `role_or_permission` (Spatie), `chat.enabled`, `storage.available`, `company.storage.available`, `workspace.admin`, `super.admin`, `module` (`EnsureModuleEnabled`).

Route groups and their protection:

| Group | Where | Protection |
| --- | --- | --- |
| Public | `routes/web.php` top | `/`, `/privacy`, `/terms`, `/share/{token}/*` (throttled unlock `throttle:10,1`, signed downloads), `/invitations/{token}`, OAuth redirect/callback, dev login (local only) |
| Authenticated central | `auth` (+ `verified` for most) | profile, avatar, notifications, notification preferences, API tokens, chat (`chat.enabled`) |
| Landing | `auth, verified` | `/app` (`WorkspaceLandingController`), `/home`, `/onboarding/workspace` |
| Admin | `auth, verified, super.admin`, prefix `/admin` | users, roles, permissions, workspaces, modules, mail (SMTP + layout), settings, storage, backups, system, monitoring, health pings, impersonate |
| Delegated admin | `auth, verified, can:manage email templates`, prefix `/admin` | mail page + per-template edit/preview/test |
| Workspace | `web, auth, verified` + `ResolveWorkspace` (multi-tenant) or `BindDefaultWorkspace` (single-tenant) | dashboard, profile, notifications, personal/company/entity files, equipment + categories (`module:*`), members + invitations (`workspace.admin`), workspace module settings (`workspace.admin`) |

**Controller responsibilities.** Controllers are thin-to-medium: they resolve the tenant (`WorkspaceContext` / `$request->attributes->get('workspace')`), authorize (policies, `Workspace::canManageFiles/canManageEquipment`, Spatie team-scoped checks), validate (inline `$request->validate` except the two admin Form Requests), write via models, dispatch `ResourceChanged` broadcasts explicitly (never model observers — observers would fire in seeders/tests), and return Inertia responses, JSON (live-row endpoints, chat) or downloads.

**Services / actions / registries.** `CreateWorkspace`, `CreateNewUser`/password actions (Fortify), `ModuleRegistry` (singleton enabled-map + feature resolution + purge), `DashboardWidgetRegistry` (contract-driven dashboard widgets), `StorageUsageService` (quota resolution and recomputation), `OwnerResolver` (polymorphic file-owner lookup from `owner_type`/`owner_id`), `FileMetadataExtractor`, `MjmlCompiler`, `InvitationEmailVerification`, `WorkspaceMembership` (transactional membership + team-role sync).

**Transactions.** Explicit `DB::transaction` usage is concentrated in `WorkspaceMembership` and invitation acceptance; single-row CRUD elsewhere relies on statement-level atomicity (a documented, acceptable trade-off for this codebase).

### 8.3 Exception handling and logging

- Sentry is attached via `Integration::handles($exceptions)`; `config/sentry.php` gates reporting.
- A `respond()` hook renders the token-styled Inertia error page (`resources/js/Pages/Errors/Error.vue`) for 403/404 always, and 500/503 outside local/testing; exception messages are only forwarded for 403/404 (500/503 suppress the message to avoid leaking connection strings/paths). 419 becomes a redirect back with a `flash.session.expired` warning.
- The 404 fallback route lives inside the `web` group so even unmatched URLs render the full app chrome for logged-in users.
- Logging: `config/logging.php` standard stack; opcodesio log-viewer (super-admin) and Pulse for runtime diagnostics; `RequestId` ties a response to log lines.

### 8.4 Caching

| What | Where | Invalidation |
| --- | --- | --- |
| `AppSetting::current()` singleton | Redis, `rememberForever`, cached as an **attribute array** (phpredis cannot round-trip an Eloquent model) | `saved`/`deleted` events on `AppSetting` |
| Admin users-list index | version-key pattern (`Cache::add` + `increment` on every user CRUD event) | `User::booted()` hooks |
| Spatie permission cache | Redis (`config/permission.php` cache) | Spatie registrar; team id re-set per request |
| Module enabled-map | per-request memo in `ModuleRegistry` (`forget()` after toggles) | request lifecycle |
| Compiled MJML email HTML | `email_templates.compiled_html` column | `RecompileEmailTemplatesJob` on layout save |

---

## 9. Database Architecture

### 9.1 Engine and topology

- **PostgreSQL 17** in production/local (`DB_CONNECTION=pgsql`, `config('workspaces.database.central_connection')`); **SQLite in-memory** for the Pest suite (`phpunit.xml`, `make test`).
- **One database, one schema.** `config/workspaces.php` states it explicitly; there is no per-tenant schema or connection swap (`User::getConnectionName()` returns the central connection and calls the pin "vestigial").
- Optional **table prefix** (`DB_TABLE_PREFIX`) applies to Eloquent/QueryBuilder/Schema only; raw SQL must call `DB::getTablePrefix()` (README).
- Models that must always hit the central connection (`User`, `FileItem`, `AppSetting`) override `getConnectionName()` defensively.

### 9.2 Migration inventory (45 migrations)

| Migration | Table / change |
| --- | --- |
| `0001_01_01_000000_create_users_table` | `users`, `password_reset_tokens`, `sessions` |
| `0001_01_01_000001/000002` | Laravel `cache` and `jobs` infrastructure tables |
| `2019_09_15_000010_create_workspaces_table` | `workspaces` |
| `2026_04_07_173421_create_permission_tables` | Spatie: `permissions`, `roles`, `model_has_permissions`, `model_has_roles`, `role_has_permissions` (teams layout) |
| `2026_04_07_183226_create_user_settings_table` | `user_settings` (JSONB) |
| `2026_04_09_214216_add_two_factor_columns_to_users_table` | Fortify 2FA columns on `users` |
| `2026_04_09_214216_create_personal_access_tokens_table` | Sanctum tokens |
| `2026_04_15_163656_create_activity_log_table` | Spatie activity log |
| `2026_04_15_163938_create_mail_settings_table` | `mail_settings` (singleton, encrypted SMTP) |
| `2026_04_15_164059_create_pulse_tables` | Laravel Pulse |
| `2026_04_15_171046_create_media_table` | Spatie media |
| `2026_04_15_181741_create_notifications_table` | Laravel notifications |
| `2026_04_15_204355_add_banned_at_to_users_table` | `banned_at`, `banned_reason`, `last_login_at` |
| `2026_04_15_204914_create_app_settings_table` | `app_settings` singleton |
| `2026_04_16_195151_create_workspace_user_table` | `workspace_user` (composite PK) |
| `2026_04_18_195326_create_email_templates_table` | `email_templates` (unique `slug+locale`) |
| `2026_04_19_100000..100002` | `conversations`, `conversation_user`, `messages` |
| `2026_04_20_160207_*` | `files_feature_enabled` on workspaces; `storage_used_bytes` on users; `file_items`; `storage_snapshots` |
| `2026_04_20_183115_*` | files settings on `app_settings`; soft deletes on `file_items` |
| `2026_04_20_183647_create_file_shares_table` | `file_shares` |
| `2026_04_21_100000_add_socialite_columns_to_users_table` | `provider`, `provider_id`, `provider_avatar_url` (unique pair) |
| `2026_04_21_200000_unfreeze_files_enabled_in_user_settings` | user-level files flag |
| `2026_04_23_000001_add_is_super_admin_to_users_table` | `is_super_admin` (indexed) |
| `2026_04_23_000002_add_workspace_id_to_activity_log_table` | tenant stamping on audit rows |
| `2026_04_24_100001_add_scope_to_file_items_table` | `scope` (`personal`/`company`) |
| `2026_04_24_100002_create_company_file_links_table` | `company_file_links` |
| `2026_04_24_100003/4/5` | company-files columns on workspaces; `default_personal_storage_bytes`; quota override migration |
| `2026_04_25_100000_add_polymorphic_owner_to_file_items_table` | `owner_type`/`owner_id` with **backfill + orphan guard** (refuses to tighten NOT NULL if orphans exist) |
| `2026_04_25_100000_add_profile_fields_to_users_table` | `public_id` UUID, `headline`, `bio`, `location`, `website` |
| `2026_04_25_100001_add_profile_fields_to_workspaces_table` | → **dropped again** in `2026_05_30_010000` (abandoned direction, see Section 29) |
| `2026_05_27_115000/120000` | `equipment_categories`, `equipment` (+ `default_entity_storage_bytes` on `app_settings`) |
| `2026_05_28_100000/100100` | `max_upload_bytes` on app settings; `metadata` JSON on `file_items` |
| `2026_05_28_120000/120100` | `mail_layouts`; `platform_permissions` JSON on users |
| `2026_05_29_120000_create_workspace_invitations_table` | `workspace_invitations` |
| `2026_05_30_020000/030000/050000/060000` | chat upload cap; `modules`; `workspace_module_features`; performance indexes (pg_trgm etc.) |
| `2026_05_31_010000/020000` | `enabled` column on workspace_module_features; `parent_key` on `modules` (module grouping) |

### 9.3 Cross-cutting schema conventions

- **Soft deletes** only where a trash flow exists: `file_items`, `equipment`, `equipment_categories` (`deleted_at` + trash/restore/purge endpoints and `PurgeTrashedFileItems` retention purge). Core identity tables (`users`, `workspaces`) have **no** soft deletes; user deletion cascades.
- **Timestamps** on every table; `storage_snapshots` adds a unique `(user_id, workspace_id, snapshot_date)`.
- **Polymorphic columns** exist in: `file_items.owner_type/owner_id`, `media.model_type/id`, `activity_log.subject/causer`, `model_has_roles/model_has_permissions`, `notifications.notifiable_type`, `personal_access_tokens.tokenable_type`. All are normalised through a **morph map** (Section 8.1/`AppServiceProvider::boot`) so `*_type` columns hold stable aliases (`'equipment'`, legacy `'App\\Models\\Tenant'` → `Workspace`).
- **Foreign keys** are declared with explicit delete behaviour: `cascadeOnDelete` for tenant-owned rows; `nullOnDelete` where the child must survive (e.g. `equipment.equipment_category_id`, `equipment.cover_file_item_id`, `company_file_links.company_parent_id`, invitation `invited_by_user_id`).
- **Tenant stamping** on audit data: `activity_log.workspace_id` (added 2026-04-23) lets the admin feed show which workspace an event happened in.

---

## 10. Detailed Table Descriptions

Every business-significant table, its purpose, key columns, relationships, owning module and role in the workflow. (Infrastructure tables — `cache`, `jobs`/`failed_jobs`, Pulse tables, `sessions`, `password_reset_tokens` — are standard Laravel and listed only briefly.)

### 10.1 Identity and preferences

**`users`** — the central account row. *(implemented)*
- Columns: `id`, `public_id` (UUID, unique — the only identifier exposed in URLs, non-enumerable), `first_name`, `last_name`, `email` (unique), `email_verified_at`, `password` (hashed cast), `remember_token`, Fortify 2FA columns (`two_factor_secret`, `two_factor_recovery_codes`, `two_factor_confirmed_at`), Socialite columns (`provider`, `provider_id` unique pair, `provider_avatar_url`), `banned_at` (indexed) + `banned_reason`, `last_login_at`, `is_super_admin` (indexed, default false), `platform_permissions` (JSON array), `headline`, `bio`, `location`, `website`, `storage_used_bytes`, timestamps.
- Relationships: many-to-many `workspaces` (via `workspace_user`); hasOne `UserSetting`; hasMany `FileItem` as **uploader** (`user_id`); polymorphic owner of personal files; media (`avatar` collection, single file, webp thumb/avatar conversions); belongsToMany `conversations`; morph owner of `personal_access_tokens`; Spatie roles/permissions (team-scoped).
- Module: Users. Workflow role: subject of authentication, membership, authorization, quotas and auditing. `is_super_admin` is intentionally non-fillable (mass-assignment guard commented in the model).

**`user_settings`** — one row per user; `settings` JSONB resolved against typed PHP defaults (`UserSetting::$defaults`) and mirrored in a TS shape. Holds locale, `last_workspace_slug`, per-user feature flags (e.g. files enabled), dashboard prefs. Read on every request via the Inertia share (`user_settings` prop). *(implemented)*

**`sessions`** — database-backed PHP sessions (Redis is the session store in production; the table exists for the database driver). `password_reset_tokens` — Fortify reset tokens.

### 10.2 Tenancy and membership

**`workspaces`** — the tenant. *(implemented)*
- Columns: `id`, `slug` (unique, route parameter), `name`, `status` (default `active`; `ResolveWorkspace` rejects non-active with 403), `data` (JSON, misc), `files_feature_enabled`, `company_files_enabled`, `storage_quota_bytes` (nullable override), `default_member_storage_bytes`, `storage_used_bytes`, timestamps.
- Relationships: many `users` (pivot), many `FileItem` (company scope), many `CompanyFileLink`, many `workspace_module_features`, many workspace-scoped entities (`equipment`, `equipment_categories`), polymorphic owner of company files.
- Module: Workspaces. Workflow role: the tenant boundary for everything in Section 12; also a `FileOwner` (owns the company file tree) with permission-checked file rules resolved against its own team scope.

**`workspace_user`** — membership pivot; composite PK `(workspace_id, user_id)`, both FK cascade. No role column — **roles live in `model_has_roles` with `team_id = workspace id`**, kept in sync through `WorkspaceMembership` (transactional attach + Spatie team role assignment).

**`workspace_invitations`** — email invitations. Columns: `workspace_id` (FK cascade), `email`, `role` (default `User`), `token` (64 chars, unique), `invited_by_user_id` (nullable FK), `expires_at`, `accepted_at`, timestamps; index `(workspace_id, email)`. Flow: workspace admin creates under `/members/invitations` → invitee opens public `/invitations/{token}` → register/login threads through `WorkspaceLandingController` which completes the join. *(implemented)*

### 10.3 Authorization

**`roles` / `permissions` / `model_has_roles` / `model_has_permissions` / `role_has_permissions`** — Spatie Permission with `teams` enabled (`config/permission.php`). *(implemented)*
- `roles.team_id` is **nullable**: seeded role rows (`Admin`, `Editor`, `User`) are team-agnostic *templates* (`team_id = null`); assignments in `model_has_roles` stamp the workspace id as `team_id`. Every `hasRole`/`can` check auto-scopes to the active workspace's team id (set by `WorkspaceContext`).
- Seeded workspace permissions (19): dashboard view, workspace users/settings management, profile, granular file permissions (`upload files`, `create folders`, `rename files`, `delete files`, `share files`), company-file permissions (`view/upload to/create company folders/share to/manage company files`), cross-cutting `manage all files`, module `manage equipment`. Role matrix in Section 14.
- Platform-level powers are **not** Spatie roles: super-admin is the `users.is_super_admin` column (+ `Gate::before`), and `manage email templates` is a gate backed by `users.platform_permissions`. Rationale (documented in code): the teams schema cannot represent team-less assignments.

### 10.4 Files and storage

**`file_items`** — the file/folder tree for every owner. *(implemented)*
- Columns: `id`, `uuid` (unique; drives public share URLs), `workspace_id` (FK cascade), `user_id` (FK cascade — **uploader/creator** since the polymorphic-owner migration), `owner_type` + `owner_id` (NOT NULL after backfill; morph to `User`, `Workspace` or `Equipment` today), `parent_id` (self-FK cascade; folder hierarchy), `scope` (`personal` | `company`), `type` (`folder` | `file`), `name`, `mime_type`, `size` (bytes), `metadata` (JSON: extracted metadata), `deleted_at` (soft deletes), timestamps.
- Indexes: `(workspace_id, user_id, parent_id)`, `(workspace_id, user_id, name)`, `file_items_owner_listing_idx (workspace_id, owner_type, owner_id, parent_id)`, `file_items_owner_name_idx (workspace_id, owner_type, owner_id, name)`, pg_trgm GIN on `name`.
- Relationships: belongsTo `workspace`, `creator` (user), morph `owner`, self `parent`/`children`, hasOne `companyLink`, morphMany media (previews), morphMany `file_shares`.
- Module: Files. Workflow role: personal files (`scope=personal`, owner=user), company tree (`scope=company`, owner=workspace), entity documents (owner=any `FileOwner`); drives storage accounting (`StorageUsageService` recomputation), previews, sharing and trash.

**`company_file_links`** — the join that exposes a personal file inside the company tree. `workspace_id`, `file_item_id` (must be personal file), `company_parent_id` (nullable FK to a company folder; `nullOnDelete` demotes the link to the company root instead of unsharing), `shared_by_user_id` (nullable). Unique `(workspace_id, file_item_id)` — re-linking moves rather than duplicates. *(implemented)*

**`file_shares`** — public share links. `token` (40 chars, unique), `file_item_id`, `created_by` (nullable), `expires_at` (dateTime), `password_hash` (optional), `view_count`, `last_viewed_at`; index `(file_item_id, expires_at)`. Quick signed links (Laravel signed URLs) use no DB row. *(implemented)*

**`storage_snapshots`** — daily usage history per (user, workspace): `bytes_used`, `file_count`, unique `(user_id, workspace_id, snapshot_date)`. Written by the scheduled `SnapshotStorageUsage` command; powers the `/admin/storage` trend. *(implemented)*

**`media`** — Spatie Media Library rows: physical file metadata, collections (user `avatar`, `file_items` previews, chat attachments) and generated conversions (image thumb/medium/large/xlarge, video poster + H.264). *(implemented)*

### 10.5 Business modules

**`equipment`** — the reference file-owning entity. `workspace_id` (FK cascade), `name`, `equipment_category_id` (nullable FK `nullOnDelete` → survives as "uncategorised"), `serial`, `notes`, `cover_file_item_id` (nullable FK `nullOnDelete` → thumbnail/cover), `deleted_at`, timestamps; index `(workspace_id, name)` + trigram indexes. Uses `BelongsToWorkspace` (auto-scope/auto-stamp) and `HasFiles`; implements `FileOwner` via `canManageEquipment` on the workspace. *(implemented — demo/reference module)*

**`equipment_categories`** — the reference related-entity/lean module. `workspace_id`, `name`, `color` (hex, nullable), `description`, `deleted_at`, timestamps; index `(workspace_id, name)`. `EquipmentCategory hasMany Equipment`. *(implemented — demo/reference module)*

**`modules`** — platform registry of optional domain modules. `key` (unique), `name`, `enabled`, `morph_alias` (links to entity for stats/purge), `capabilities` (JSON — what the code ships, the toggle ceiling), `features` (JSON — super-admin runtime toggles, clamped to capabilities), `parent_key` (self-referential grouping, e.g. `equipment_category` under `equipment`), timestamps. *(implemented)*

**`workspace_module_features`** — per-workspace partial overrides: `workspace_id`, `module_id`, `enabled`, `features` JSON (absent keys inherit the platform feature). Unique `(workspace_id, module_id)`. *(implemented)*

### 10.6 Communication

**`conversations`** — 1:1 or group chat: `created_by` (nullable FK), `title`, `is_group`, `last_message_at`. **`conversation_user`** — participants: `conversation_id`, `user_id`, `last_read_at`; unique per pair + lookup index. **`messages`** — `conversation_id` (FK), `user_id` (nullable — sender deleted ⇒ anonymous), `body` (text, optionally encrypted via `config/chat.php`), `type`, timestamps. Chat is **workspace-agnostic** (participants are users, not workspace members). *(implemented)*

### 10.7 Settings, mail and audit

**`app_settings`** — singleton. Access gates (`site_up`, `registration_open`, `login_enabled`, `require_email_verification`), policies (`default_role`, `require_2fa_for_admins`, `send_welcome_notification`), presentation (`maintenance_message`, `announcement_banner`, `announcement_severity`), files/storage (`files_feature_enabled`, `max_share_days`, `default_personal_storage_bytes` 5 GB default, `default_entity_storage_bytes`, `max_upload_bytes` 50 MB, `chat_max_upload_bytes` 10 MB). Redis-cached forever, busted on save. *(implemented)*

**`mail_settings`** — singleton SMTP transport (encrypted fields) + test-send target. **`mail_layouts`** — singleton MJML branding wrapper (colors, font, header text/image mode, footer text with template variables); saving dispatches `RecompileEmailTemplatesJob`. **`email_templates`** — per-slug, per-locale editable copy: unique `(slug, locale)`, `subject`, `heading`, `body`, `action_text/url`, `variables` JSONB, `compiled_html` (cached render). Registry of record is `config/mail-templates.php`; `mail:sync-templates` seeds without clobbering dashboard edits. *(implemented)*

**`activity_log`** — Spatie activity log: `log_name`, `description`, `subject` morph, `event`, `causer` morph, `attribute_changes` JSON, `properties` JSON, plus `workspace_id` (tenant stamping). `User` and `FileItem` (and module entities via the `log` feature) log dirty attribute changes; surfaced in `/admin/monitoring`. *(implemented)*

**`notifications`** — Laravel database notifications (bell inbox), with a partial index for unread-badge counts.

---

## 11. Entity-Relationship Diagram

Every entity and relationship below exists in migrations/models. *(No property/lease/branch entities are shown — none exist.)*

```mermaid
erDiagram
    users ||--o| user_settings : "has one"
    users ||--o{ workspace_user : "membership"
    workspaces ||--o{ workspace_user : "membership"
    users ||--o{ workspace_invitations : "invited_by (nullable)"
    workspaces ||--o{ workspace_invitations : "invites into"

    users ||--o{ model_has_roles : "Spatie assignment"
    roles ||--o{ model_has_roles : "template (team_id null)"
    model_has_roles {
        bigint role_id FK
        bigint team_id "workspace id"
        bigint model_id
        string model_type
    }
    roles ||--o{ role_has_permissions : "grants"
    permissions ||--o{ role_has_permissions : "granted by"

    workspaces ||--o{ file_items : "scopes (workspace_id)"
    users ||--o{ file_items : "uploads (user_id)"
    file_items ||--o{ file_items : "parent folder"
    file_items ||--o| company_file_links : "personal file linked"
    workspaces ||--o{ company_file_links : "owning workspace"
    users |o--o{ company_file_links : "shared_by (nullable)"
    file_items ||--o{ file_shares : "public shares"
    users |o--o{ file_shares : "created_by (nullable)"
    file_items ||--o{ media : "previews (Spatie)"

    workspaces ||--o{ equipment_categories : "scopes"
    workspaces ||--o{ equipment : "scopes"
    equipment_categories |o--o{ equipment : "belongsTo (nullOnDelete)"
    file_items |o--o| equipment : "cover (nullOnDelete)"

    workspaces ||--o{ workspace_module_features : "overrides"
    modules ||--o{ workspace_module_features : "overridden by"
    modules ||--o{ modules : "parent_key grouping"

    users ||--o{ conversation_user : "participates"
    conversations ||--o{ conversation_user : "participants"
    users |o--o{ conversations : "created_by (nullable)"
    conversations ||--o{ messages : "contains"
    users |o--o{ messages : "sender (nullable)"

    users ||--o{ notifications : "notifiable (morph)"
    users ||--o{ personal_access_tokens : "tokenable (morph)"
    users ||--o{ activity_log : "causer (morph)"
    activity_log {
        string log_name
        text description
        bigint workspace_id "tenant stamp"
        json attribute_changes
    }

    users {
        bigint id PK
        uuid public_id UK "URL-safe identity"
        string email UK
        boolean is_super_admin "platform flag, not a role"
        json platform_permissions "capability grants"
        timestamp banned_at "nullable"
        bigint storage_used_bytes
    }
    workspaces {
        bigint id PK
        string slug UK "route key"
        string status "active gate"
        boolean files_feature_enabled
        boolean company_files_enabled
        bigint storage_quota_bytes "nullable override"
    }
    file_items {
        bigint id PK
        uuid uuid UK
        bigint workspace_id FK
        bigint user_id FK "uploader"
        string owner_type "morph: User|Workspace|Equipment"
        bigint owner_id
        bigint parent_id FK "self"
        string scope "personal|company"
        string type "folder|file"
        bigint size
        timestamp deleted_at "trash"
    }
    file_shares {
        string token UK
        bigint file_item_id FK
        datetime expires_at
        string password_hash "nullable"
        int view_count
    }
    equipment {
        bigint id PK
        bigint workspace_id FK
        bigint equipment_category_id FK "nullable"
        bigint cover_file_item_id FK "nullable"
        string name
        string serial "nullable"
        timestamp deleted_at
    }
    equipment_categories {
        bigint id PK
        bigint workspace_id FK
        string name
        string color "nullable"
        timestamp deleted_at
    }
    modules {
        bigint id PK
        string key UK
        boolean enabled
        string morph_alias "nullable"
        json capabilities "code ceiling"
        json features "platform toggles"
        string parent_key "nullable"
    }
    workspace_module_features {
        bigint workspace_id FK
        bigint module_id FK
        boolean enabled
        json features "partial override"
    }
    conversations {
        bigint id PK
        bigint created_by FK "nullable"
        boolean is_group
        timestamp last_message_at
    }
    messages {
        bigint id PK
        bigint conversation_id FK
        bigint user_id FK "nullable sender"
        text body "optionally encrypted"
    }
    email_templates {
        string slug "unique per locale"
        string locale "en|no"
        text body
        mediumtext compiled_html
    }
    app_settings {
        boolean registration_open
        boolean login_enabled
        boolean files_feature_enabled
        bigint default_personal_storage_bytes
        bigint max_upload_bytes
        bigint chat_max_upload_bytes
    }
```

**Proposed target-state note:** in a future property domain, a `properties` table would be added as another workspace-scoped, soft-deleting, file-owning entity exactly in the shape of `equipment` (Section 28.3). It is intentionally **not** drawn here, because drawing it would imply a schema that does not exist.

---

## 12. Multi-Tenancy Architecture

### 12.1 The isolation model

Single-database, **row-level** tenancy. The chain that makes it safe:

1. **Route shape.** `WORKSPACES_ENABLED=true` mounts `routes/workspace.php` under `/w/{workspace}` with middleware `web, auth, verified, ResolveWorkspace`. `false` mounts the same routes at the root with `BindDefaultWorkspace` (one default workspace; the app reads like a normal single-tenant Laravel app).
2. **Resolution.** `ResolveWorkspace` loads the workspace by slug, 404s if missing, 403s if `status !== 'active'`, 403s unless the user is a member **or** super-admin (super-admin bypass = support access, by design), remembers `last_workspace_slug` in user settings, then activates the context.
3. **Activation.** `WorkspaceContext` (singleton) stores the workspace **and** points `PermissionRegistrar::setPermissionsTeamId()` at it — from this moment every Spatie check resolves against the user's role *in this workspace*. `runFor()` restores the previous context afterwards, so long-lived workers never leak tenant context between requests/jobs.
4. **Query isolation.** Any model using `BelongsToWorkspace` gets a global scope `where(table.workspace_id = context.id)` — column-qualified so joins stay safe — and a `creating` hook that stamps `workspace_id` automatically. Forgetting a `where` cannot leak rows. The scope is **inert when no context is active** (central/admin routes), so platform admins query across workspaces; explicit bypass is `Model::withoutGlobalScope('workspace')`.
5. **Permission scoping.** Roles are per-workspace via `model_has_roles.team_id`. When authorization is asked about a *specific* workspace from outside its request context (e.g. `Workspace::canManageFiles`, `HandleInertiaRequests::workspaceCapabilities`), the code temporarily sets the team id, resets cached role relations, checks, and restores — both sides guarded so scopes never leak.
6. **Super-admin.** `users.is_super_admin` + `Gate::before` returns `true` for every ability; `EnsureSuperAdmin` guards `/admin/*`; `canImpersonate` is super-admin-only and `canBeImpersonated` excludes super-admins. `users.platform_permissions` carries grantable platform capabilities (e.g. `manage_email_templates`) that cannot be represented as team-less Spatie assignments.
7. **Cross-tenant data protection at the edges.** Broadcast channels authorize membership or super-admin (`workspace.{id}.resources`, `workspace.{id}.files`); chat authorizes participation only; public share links are tokenised (optionally password-gated, expiring, view-counted); profile URLs use non-enumerable `public_id` UUIDs; `ResourceChanged` payloads carry `{resource, action, id}` only — never row data.

### Diagram 2 — Database and tenancy architecture

```mermaid
flowchart TD
    subgraph Platform["Platform level (no workspace context — scope inert)"]
        SA["Super admin<br/>users.is_super_admin = true<br/>Gate::before bypass"]
        ADM["/admin/* routes<br/>users, workspaces, roles, permissions,<br/>modules, mail, settings, backups, monitoring"]
        MODREG["modules registry<br/>(platform feature toggles)"]
        APPSET["app_settings singleton<br/>(Redis-cached)"]
    end

    subgraph WS_A["Workspace A (slug a)"]
        direction TB
        MEM_A["workspace_user pivot<br/>members + team_id = A roles"]
        FILES_A["file_items scope A<br/>(personal + company)"]
        EQ_A["equipment scope A"]
        MOD_A["workspace_module_features A<br/>(feature overrides)"]
    end

    subgraph WS_B["Workspace B (slug b)"]
        direction TB
        MEM_B["workspace_user pivot<br/>members + team_id = B roles"]
        FILES_B["file_items scope B"]
        EQ_B["equipment scope B"]
    end

    U["users table<br/>(single shared row-level store)"]

    SA --> ADM
    ADM -->|"queries all rows<br/>(scope inert)"| U
    ADM --> MODREG
    ADM --> APPSET

    subgraph RequestMW["Request resolution"]
        RESOLVE["ResolveWorkspace middleware<br/>slug → workspace, membership check,<br/>WorkspaceContext.set(), Spatie team id"]
    end

    RESOLVE -->|"context = A"| WS_A
    RESOLVE -->|"context = B"| WS_B
    MEM_A --> U
    MEM_B --> U

    SCOPE["BelongsToWorkspace global scope<br/>WHERE workspace_id = context.id<br/>+ auto-stamp on create"]
    SCOPE -.-> FILES_A
    SCOPE -.-> FILES_B
    SCOPE -.-> EQ_A
    SCOPE -.-> EQ_B

    TEAM["Spatie Permission teams<br/>model_has_roles.team_id = workspace id"]
    TEAM -.-> MEM_A
    TEAM -.-> MEM_B
```

**Key property:** there is exactly **one** `users` table and **one** `workspaces` table; separation is achieved purely by the pivot, the team-scoped role assignments and the global scope. A user in both workspaces sees workspace A rows only while workspace A is the active context, and holds potentially different roles in each.

### 12.2 Boundary summary

| Boundary | Enforced by |
| --- | --- |
| Workspace → rows | `BelongsToWorkspace` global scope + create-stamp |
| Workspace → roles | Spatie teams (`team_id`), set by `WorkspaceContext` |
| Entry to a workspace | `ResolveWorkspace` (active status + membership or super-admin) |
| Workspace admin actions | `EnsureWorkspaceAdmin` (`role:Admin` under active team) |
| Platform admin | `EnsureSuperAdmin` + `Gate::before` |
| Real-time channels | `routes/channels.php` authorizers (membership / super-admin / participation) |
| Public file exposure | `file_shares` tokens (+ optional password/expiry), signed URLs |
| Module features | `EnsureModuleEnabled` + layered flags (Section 17) |

---

## 13. Authentication and Authorization

### 13.1 Authentication *(implemented)*

- **Fortify (headless)** owns: login, registration, email verification, password reset, password confirmation, TOTP 2FA with recovery codes. Views are Inertia pages registered by `FortifyServiceProvider`; `config('fortify.home') = '/app'`.
- `authenticateUsing()` loads by email, checks password **and ban state**, stamps `last_login_at`; invalid/banned yields a generic error (no user enumeration).
- `LoginResponse` verifies pending invitations, checks email verification, then redirects to `/app`, where `WorkspaceLandingController` routes the user to their single workspace, a picker, or onboarding (`create_own` mode).
- **Session** auth is primary (Redis sessions); **Sanctum** provides self-service personal access tokens (`/settings/tokens`).
- **Socialite** OAuth for Google/GitHub, provider-gated at runtime (controller 404s disabled providers; routes registered unconditionally so callbacks survive toggling without route-cache rebuild).
- Password rules live in `PasswordValidationRules` (Fortify action); `APP_BCRYPT_ROUNDS=12`.

### 13.2 Authorization layers

| Layer | Mechanism | Example |
| --- | --- | --- |
| Route middleware | `super.admin`, `workspace.admin`, `role:*`, `permission:*`, `module:*`, `chat.enabled`, `storage.available` | `/admin` group; `module:equipment` group |
| Gates | `Gate::before` super-admin bypass; explicit gates `viewPulse`, `viewLogViewer`, `manage email templates` | `AppServiceProvider::boot` |
| Policies | `FileItemPolicy` (file mutations), `UserProfilePolicy` (profile visibility) | entity files, `/u/{public_id}` |
| Model-level contract | `FileOwner::canManageFiles/canViewFiles` on `User`, `Workspace`, `Equipment`; `Workspace::canManageEquipment` (team-scoped `manage equipment`) | `EntityFileController`, `EquipmentController` |
| Inline tenant checks | controller `currentTenant()` + permission checks | most workspace controllers |

### 13.3 Request authorization walkthrough (typical)

`POST /w/{workspace}/equipment` → `web` group → `auth`, `verified`, `ResolveWorkspace` (activates context + team id) → `module:equipment` (`EnsureModuleEnabled` checks platform + workspace + parent cascade) → `EquipmentController::store` → `Workspace::canManageEquipment($user)` (super-admin / `manage all files` / team-scoped `manage equipment`) → validate (category `exists` rule scoped to the workspace — note: `exists:` validation runs on the default connection, so user/entity validation uses closure rules per the AGENTS.md gotcha) → `Equipment::create` (workspace auto-stamped) → `broadcastResourceChanged('equipment', 'created', id, workspaceId)` → redirect with flash.

---

## 14. User Roles and Permissions

### 14.1 Actor model

| Actor | Definition | Powers |
| --- | --- | --- |
| **Super admin** | `users.is_super_admin = true` (column, not a role) | Everything (`Gate::before`); `/admin/*`; enters any active workspace without membership; only actor who can impersonate; manages SMTP, layout, modules, backups, workspaces, platform roles/permissions |
| **Delegated platform capability** | `users.platform_permissions` JSON (e.g. `manage_email_templates`) gated by `Gate::define('manage email templates')` | Email template editing only; granted from the admin user page |
| **Workspace Admin** | Spatie role `Admin` assigned with `team_id = workspace` | Members management (`/w/{slug}/members` + invitations + role assignment), workspace module-feature overrides, company-file administration, all workspace permissions |
| **Editor** | Spatie role `Editor` (team-scoped) | Content management: files + company contributions + `manage equipment`; no company-file administration |
| **User** | Spatie role `User` (team-scoped; also `app_settings.default_role`) | Dashboard, own profile, own files, view company files, share own files to company |
| **Guest / public** | unauthenticated | `/`, legal pages, token-based share viewing/unlock, invitation acceptance, OAuth entry |

### 14.2 Permission matrix (from `RoleAndPermissionSeeder`)

| Permission | Admin | Editor | User |
| --- | :-: | :-: | :-: |
| view dashboard | ✓ | ✓ | ✓ |
| manage profile | ✓ | ✓ | ✓ |
| manage workspace users | ✓ | — | — |
| manage workspace settings | ✓ | — | — |
| upload files / create folders / rename files / delete files / share files | ✓ | ✓ | ✓ |
| view company files | ✓ | ✓ | ✓ |
| upload to company files | ✓ | ✓ | — |
| create company folders | ✓ | ✓ | — |
| share files to company | ✓ | ✓ | ✓ |
| manage company files | ✓ | — | — |
| manage all files | ✓ | — | — |
| manage equipment | ✓ | ✓ | — |

Role rows are templates (`team_id = null`); every real assignment carries the workspace id, so the same person can be Admin in workspace A and User in workspace B. Additional permissions can be created from `/admin/permissions` and attached to roles in `/admin/roles/{role}`.

---

## 15. Frontend Architecture

### 15.1 Stack and entry flow

- `resources/js/app.ts`: `createInertiaApp` → resolves `./Pages/{name}.vue` via **lazy** `import.meta.glob` (per-page chunks) → registers Pinia (+ persistedstate), vue-i18n, PrimeVue (Aura) + Toast/Confirm services, progress bar; guarded PWA SW registration (prod + flag + browser only).
- `resources/js/ssr.ts` mirrors the stack for opt-in SSR and **never imports `./bootstrap`** (which boots Echo/Pusher and touches `window`).
- `resources/js/bootstrap.ts` initialises Echo from `VITE_REVERB_*` (skips if unset → `window.Echo` absent → all live features no-op gracefully).
- Pre-hydration theme script in `resources/views/app.blade.php` sets `<html data-theme/data-accent/data-density>` outside the Vue root (no hydration mismatch).

### 15.2 Layout hierarchy

```
AppLayout (minimal app chrome)
├── CommandLayout (authenticated shell: Rail + Topbar; calls useLivePageFallback once)
│   ├── Rail (data-driven nav: useSidebarItems — role/module/feature gated)
│   ├── Topbar (workspace switcher, search, chat dropdown, notifications bell, user menu, CommandPalette)
│   └── Pages: Dashboard, Files/*, Equipment/*, EquipmentCategories/*, Chat, Notifications,
│              Workspace/Members, Workspace/ModuleSettings, Home, Profile, Settings/*,
│              Admin/* (Overview, Users, Workspaces, Roles, Permissions, Modules, Mail,
│                        AppSettings, Storage, Backups, System, Monitoring)
├── AuthLayout (guest auth pages: Login, Register, ForgotPassword, ResetPassword,
│               VerifyEmail, TwoFactorChallenge, ConfirmPassword, RegistrationClosed)
└── PublicTopbar (Welcome, Legal, Share/Show, Share/Password, UserProfile)
```

### 15.3 Shared Inertia props (`HandleInertiaRequests::share`)

| Prop | Content | Notes |
| --- | --- | --- |
| `auth.user` | profile, avatar URLs, **roles**, **all permission names**, `is_super_admin`, unread counts, `is_impersonating` | lazy `fn()` so roles resolve **after** the team id is set |
| `auth.can` | platform capability map (`manage_email_templates`) | nav gating |
| `user_settings` | resolved per-user preferences (or defaults for guests) | never deferred |
| `app_settings` | registration/login gates, announcement, files flag, chat upload cap | Redis-cached backend |
| `workspace` | active workspace profile (null on central routes) | |
| `current_workspace` | workspace the rail is scoped to, **including workspace-scoped capabilities** (`is_admin`, `can_view_company_files`) resolved even on central routes with temporary team-id switching | |
| `available_workspaces` | membership list for the switcher (cap 50) | `Inertia::defer` — loads after first paint |
| `modules` | per-module `{enabled, files, log}` resolved for the current tenant | gates routes + sidebar |
| `locale`, `flash.*`, `request_id`, `workspaces.enabled`, `chat.enabled`, `oauth.providers`, `debug.easy_login_enabled` | | |

### 15.4 Pages ↔ routes mapping (spot evidence)

| Inertia page | Backend route |
| --- | --- |
| `Welcome.vue`, `Legal.vue` | `/`, `/privacy`, `/terms` |
| `Auth/*.vue` | Fortify routes (views registered by `FortifyServiceProvider`) |
| `Workspaces/Picker.vue`, `Workspaces/Create.vue` | `/app`, `/onboarding/workspace` |
| `Dashboard.vue` | `/w/{slug}/dashboard` → `DashboardController` (stats + widget registry) |
| `Files/Index.vue`, `Files/Company/Index.vue`, `Files/*/Trash.vue` | `/files*`, `/files/company*` (FileItem/CompanyFile/Trash controllers) |
| `Equipment/{Index,Show,Trash}.vue` | `/equipment*` (`module:equipment` group) |
| `EquipmentCategories/*.vue` | `/equipment-categories*` (`module:equipment_category` group) |
| `Chat.vue` | `/chat*` (`chat.enabled` group) |
| `Workspace/Members/Index.vue` | `/members` (`workspace.admin`) |
| `Workspace/ModuleSettings.vue` | `/settings/modules` (`workspace.admin`) |
| `Admin/*.vue` | `/admin/*` (`super.admin`) |
| `Share/Show.vue`, `Share/Password.vue` | public `/share/{token}` |
| `Errors/Error.vue` | exception hook render for 403/404/500/503 |
| `Home.vue`, `Profile.vue`, `Notifications/Index.vue`, `Settings/{ApiTokens,Notifications}.vue`, `UserProfile.vue`, `Maintenance.vue` | `/home`, `/profile`, `/notifications*`, `/settings/*`, `/u/{public_id}`, maintenance state |

### 15.5 State, composables and design system

- **Pinia:** only `stores/notifications.ts` (recent-notification feed, fed by the layout's single user-channel subscription). Everything else stays in SSR-aware singleton composables — a deliberate, documented choice.
- **Key composables:** `useLiveList` (surgical single-row patching from change pings), `useLiveReload`, `useLivePage` (systemic fallback registered in `CommandLayout`, suppressed when a page has its own handler), `useUserChannel` (private user channel), `useUnreadCounts`, `useSidebarItems` (data-driven, permission/module-gated nav), `useWorkspace`, `useModuleFeatures`, `useSettings`/`useTweaks` (theme/accent/density via CSS vars), `useFlashToast`/`useCommandToasts`, `useConfirm` (PrimeVue ConfirmDialog; `window.confirm` is forbidden), `useDateTime`, `useFileMedia`, `useChat`, `useInstallPrompt`.
- **Command design system:** token-driven primitives in `resources/js/Components/Command/` (`Button`, `Dialog`, `Field`, `Select`, `Toggle`, `DataTable`, `Tabs`, `MenuDropdown`, `ToastStack`, `Skeleton`, `CommandPalette`, `WorkspaceSwitcher`, …) styled by CSS variables in `tokens.css`; themes dark/light/high-contrast via `data-*` attributes. Tailwind is used for layout only; raw color utilities are forbidden by convention. PrimeVue remains only for `DataTable`, `MultiSelect`, `ConfirmDialog`, `Password`.

### 15.6 Performance and resilience posture

- Per-page code splitting; stable vendor chunks (`manualChunks`); `<Link prefetch>` on rail navigation; `Inertia::defer` for `available_workspaces` and heavy non-critical props; `<WhenVisible>` for below-the-fold data; history encryption on (back button cannot reveal data after logout).
- SSR-guard rule: any `window`/`document`/`localStorage` access must be in `onMounted` or behind a `typeof … === 'undefined'` guard (idiom shown in `useSettings`, `useUserChannel`).
- Responsive verification is part of the maintenance checklist (Chrome DevTools MCP widths), and the Command layout collapses the rail on narrow screens.

### Diagram 7 — Frontend architecture

```mermaid
flowchart LR
    subgraph Browser
        APP["app.ts<br/>createInertiaApp"]
        LAYOUTS["Layouts<br/>CommandLayout / AuthLayout / AppLayout"]
        PAGES["Pages (lazy chunks)<br/>resources/js/Pages/**"]
        CMD["Command primitives<br/>+ tokens.css"]
        COMP["Feature components<br/>Files/*, Chat/*, Equipment/*, Admin/*"]
        COMP2["Composables<br/>useLiveList, useSidebarItems,<br/>useSettings, useChat, ..."]
        STORE["Pinia: notifications store"]
        ECHO["Echo client"]
        I18N["vue-i18n en/no"]
    end

    APP --> PAGES --> LAYOUTS
    LAYOUTS --> CMD
    LAYOUTS --> COMP
    COMP --> COMP2
    LAYOUTS --> STORE
    APP --> I18N

    subgraph Backend
        INERTIA["HandleInertiaRequests<br/>shared props"]
        ROUTES["Laravel routes"]
        CHAN["Broadcast channels"]
    end

    PAGES -->|"Inertia visits<br/>(XHR + partial reload)"| INERTIA
    INERTIA --> ROUTES
    COMP2 -->|"JSON endpoints<br/>(live-row, chat, file details)"| ROUTES
    ECHO -->|"wss"| CHAN
    STORE -->|"subscribes"| ECHO
```

---

## 16. Backend Request Lifecycle

### Diagram 6 — Request lifecycle (authenticated workspace request)

```mermaid
sequenceDiagram
    participant B as Browser (Inertia)
    participant N as nginx
    participant F as php-fpm
    participant G as Global middleware<br/>(RequestId, SecurityHeaders)
    participant W as web group middleware<br/>(SetLocale, HandleInertia,<br/>NotBanned, EnforceAppSettings)
    participant A as auth + verified
    participant R as ResolveWorkspace
    participant M as module:equipment<br/>(EnsureModuleEnabled)
    participant C as EquipmentController
    participant S as Services/Registry
    participant E as Eloquent (BelongsToWorkspace)
    participant DB as PostgreSQL
    participant Q as Horizon → Reverb

    B->>N: GET /w/acme/equipment
    N->>F: fastcgi_pass
    F->>G: request
    G->>W: request id + security headers applied
    W->>A: locale set, shared props registered,<br/>ban + app-settings gates passed
    A->>R: session user verified
    R->>R: slug → Workspace, status=active,<br/>member or super-admin
    R->>M: WorkspaceContext.set(ws) +<br/>Spatie team id = ws.id
    M->>C: module enabled (platform/workspace/parent)
    C->>S: authorize via Workspace::canManageEquipment<br/>(team-scoped permission)
    C->>E: Equipment::query() (+ withCount, filters)
    E->>DB: SELECT ... WHERE workspace_id = ws.id (global scope)
    DB-->>E: rows
    E-->>C: collection
    C->>C: shape rows (shared with liveRow endpoint)
    C-->>B: Inertia::render('Equipment/Index', props)
    Note over B: Vue page renders list,<br/>useLiveList subscribes to<br/>workspace.{id}.resources
    opt mutation elsewhere
        Q-->>B: ResourceChanged ping → surgical row fetch / partial reload
    end
```

For **admin/central** requests, `ResolveWorkspace`/`BindDefaultWorkspace` are absent, the `WorkspaceContext` stays empty, the `BelongsToWorkspace` scope is inert (cross-workspace queries allowed), and authorization relies on `EnsureSuperAdmin` + `Gate::before`.

For **single-tenant** mode (`WORKSPACES_ENABLED=false`) the same workspace routes mount at the root with `BindDefaultWorkspace`, which activates the default workspace for every authenticated request — identical downstream behaviour, different URL shape.

---

## 17. Feature Flags and Module Architecture

### 17.1 Module registry

`modules` (platform) + `workspace_module_features` (per-workspace) + `ModuleRegistry` (singleton resolution) + `EnsureModuleEnabled` middleware + `make:module` scaffolder form the extension backbone:

- **Capabilities** = what the module's *code* ships (`files`, `log`) — the ceiling; seeded by `ModuleSeeder`, not user-editable.
- **Platform features** = super-admin toggles in `/admin/modules`, clamped to capabilities; `enabled` drives route availability and sidebar entries.
- **Workspace overrides** = partial JSON maps (`{"files": false}`), absent keys inherit the platform value; `parent_key` cascades (disabling `equipment` disables `equipment_category`).
- **Purge** = `ModuleController::purge` deletes a module's records via its morph alias.
- New modules are scaffolded by `php artisan make:module <Name>` and follow the Equipment reference (Section 28.3).

### 17.2 Layered flag resolution (global → workspace → user)

```
effective(feature) =
    UserSetting.settings[feature]            # per-user opt-in/out (files, etc.)
    ?? workspace override                    # workspaces.<x>_feature_enabled / workspace_module_features
    ?? app_settings / modules.features       # platform level
    ?? code default
```

The same resolution is executed server-side (middleware aborts 403/404, controllers skip work) and client-side (shared props gate nav links and UI surfaces), so the two can never disagree about *what is visible* versus *what is callable*.

---

## 18. File and Media Management

- **Ownership model:** `FileItem.owner_type/owner_id` (morph map: `User`, `Workspace`, `equipment` today) + `user_id` (uploader) + `scope` (personal/company). Any model implementing the `FileOwner` contract + `HasFiles` can own a tree; registration requires a morph-map alias, `config('files.allowed_owner_types')` entry, a route and an `<EntityFiles>` browser (documented in `AGENTS.md` and implemented by `EntityFileController` + `OwnerResolver`).
- **Quota resolution** (`StorageUsageService::effectiveQuota`): per-row override → owner-type default (`default_personal_storage_bytes` / `default_entity_storage_bytes`) → app default → unlimited. `null` = inherit, `-1` = explicit unlimited, `0` = blocked, `N` = cap. `EnsureStorageAvailable` (owner-aware) guards uploads; usage recomputation keeps `users.storage_used_bytes` / workspace counters current; snapshots feed the admin dashboard.
- **Previews (queued):** image conversions thumb/medium/large/xlarge; video poster + H.264 transcode (ffmpeg); PDF/Office → image via Gotenberg then Imagick; metadata extraction (`FileMetadataExtractor`); text/markdown inline preview; completion broadcasts `FileItemUpdated` so open pages refresh.
- **Sharing:** full shares (`file_shares`: token, optional password, expiry, view counting) rendered publicly at `/share/{token}` (+ password unlock page, throttled); quick signed URLs (`FileShareController::quickSignedLink`) with no DB row; sharing a personal file into the company tree uses `company_file_links`.
- **Trash:** soft deletes + trash pages per scope; restore/force-delete/empty endpoints; scheduled `PurgeTrashedFileItems` hard-deletes after the retention window; deleting a user cascades their uploads; deleting a workspace cascades its files.
- **Upload limits:** PHP 500M / nginx client_max_body_size; app-level `max_upload_bytes` (files) and `chat_max_upload_bytes` (chat attachments) enforced server-side and surfaced to the frontend via shared props.

---

## 19. Real-Time and Broadcasting

- **Transport:** Reverb (WebSocket server, supervised, port 8080) + Laravel Echo; requires `BROADCAST_CONNECTION=reverb` **and** a running Horizon worker (broadcasts are queued). Everything degrades to a no-op if either is down.
- **Channels** (`routes/channels.php`): `App.Models.User.{id}` (self), `admin.health` + `admin.resources` (super-admin), `chat.conversation.{id}` (participants), `workspace.{id}.files` and `workspace.{id}.resources` (members + super-admin).
- **Generic change-ping pattern:** controllers call `$this->broadcastResourceChanged($resource, $action, $id, $workspaceId?)` (trait `BroadcastsResourceChanges`) after every list-visible mutation — including secondary actions (role/ban/quota/cover/membership/feature toggles). The event calls `dontBroadcastToCurrentUser()` (the actor's UI already reflects the change) and carries **only** `{resource, action, id}` — no row data, so nothing leaks to subscribers.
- **Frontend tiers:** `useLiveList` (fetch-only-the-changed-row via `live-row` JSON endpoints reusing the index row-shaper), `useLiveReload` (whole-prop partial reload for tiny surfaces), and `useLivePageFallback` (called once in `CommandLayout`; any page without a surgical handler does a debounced full reload on any ping — "new pages are live by default").
- **Other live surfaces:** chat (`MessageSent` on the conversation channel + broadcast-only `NewChatMessageNotification` navbar badge), company files (`CompanyFilesChanged` version pings), file previews (`FileItemUpdated`), admin health (`PingEvent`/`PingJob` round-trip test from `/admin` Health endpoints).

---

## 20. Notifications and Background Processing

- **Channels:** database (bell inbox at `/notifications`) + mail (MJML). Chat message alerts are broadcast-only by documented decision (navbar badge, not the inbox).
- **Template pipeline:** notification classes use the `UsesEmailTemplate` concern; slugs are declared in `config/mail-templates.php` (variables + per-locale en/no copy); `php artisan mail:sync-templates` (`EmailTemplateSeeder`) seeds copy without clobbering dashboard edits (`--fresh` resets, `--prune` drops); `TemplateMail` renders slug + variables through the `MailLayout` wrapper via `MjmlCompiler`; compiled HTML is cached in `email_templates.compiled_html` and rebuilt by `RecompileEmailTemplatesJob` when the layout changes. Admins edit per-locale content at `/admin/mail` (delegable capability); the wrapper is super-admin-only.
- **Queues:** Redis + Horizon (`config/horizon.php`); jobs include media previews/transcodes/metadata, template recompilation, `PingJob` health checks, broadcast events; scheduled tasks (`schedule:work`) include trash purge, storage snapshots, notification digest, and Spatie backups.
- **Locale in queues:** queued notifications render at the default locale, so notification `toArray()/toMail()` pass the recipient's stored locale explicitly (`User::preferredLocale()` for MailMessage).

---

## 21. Localization Architecture

- Locales: **English (`en`)** and **Norwegian (`no`)** — every visible string must exist in both.
- Frontend: vue-i18n with `resources/js/i18n/{en,no}.ts` grouped by domain (`admin.users.*`, `common.*`); literal `@` must be escaped as `{'@'}`.
- Backend: `lang/{en,no}/*.php`; `SetLocaleFromUser` applies the user's stored locale per request; `User` implements `HasLocalePreference` so notifications automatically respect it; queued notifications must pass locale explicitly (Section 20).
- Shared prop `locale` keeps the SPA in sync with the backend locale.

---

## 22. Error Handling, Observability and Reliability

- **Errors:** styled Inertia error pages for 403/404/500/503 (message suppressed on 5xx), 419 → flash redirect, Sentry reporting, `RequestId` correlation on every response and log line.
- **Monitoring:** Laravel Pulse (embedded at `/admin/monitoring`), Horizon dashboard, opcodesio log-viewer, `/admin/system` runtime snapshot (queue/Reverb/Redis health).
- **Health checks:** `/up` framework route; `HealthController` can dispatch a queue round-trip (`PingJob`) and a broadcast round-trip to verify the async stack end-to-end from the admin UI.
- **Auditability:** Spatie activity log on `User`/`FileItem`/module entities (dirty-attribute logging, `workspace_id` stamped), visible in the admin monitoring feed.
- **Backups:** Spatie laravel-backup with admin UI (`/admin/backups`): run, clean, download, prepare-restore; `config/backup.php` tunables; documented as part of the platform rather than an external process.
- **Data integrity:** FK constraints with explicit delete behaviour; composite uniqueness where duplication would corrupt semantics (workspace+file link, slug+locale, user+workspace+snapshot date); the polymorphic-owner migration refuses to run on orphaned data.

---

## 23. Security Architecture

| Area | Control (all implemented) |
| --- | --- |
| Transport | Trusted proxies with forwarded headers; HSTS via `SecurityHeaders` when secure; Secure cookies behind HTTPS |
| Headers | `SecurityHeaders` prepended globally (runs before routing); opt-in CSP via `config/security.php` (off by default — depends on integrations) |
| Authentication | Fortify + bcrypt rounds 12; TOTP 2FA + recovery codes; optional `require_2fa_for_admins` app setting; email verification enforcement; ban enforcement middleware |
| Session | Redis-backed sessions; history encryption (Inertia) so logout clears back-button history |
| Authorization | Defence in depth: route middleware → gates (`Gate::before`) → policies → model contracts → team-scoped permissions; super-admin column non-fillable (mass-assignment guard) |
| Tenancy | Global scope + create-stamp (Section 12); channel authorizers; team-scoped role checks with context save/restore |
| Input validation | `$request->validate` everywhere; two admin Form Requests; closure rules where `exists:` would hit the wrong connection; 422 JSON on `postJson` |
| File uploads | Size limits (PHP/nginx + app settings); mime awareness; previews on queue; owner-aware quota middleware; public exposure only via tokenised/expiring/password-optional share links or signed URLs |
| PII protection | `email` excluded from Scout search index (documented rationale); profile URLs use non-enumerable UUIDs; login errors generic; 5xx messages suppressed on error pages |
| Rate limiting | `throttle:10,1` on share unlock; Fortify login throttles; standard Laravel limiter available |
| Impersonation | super-admin only, cannot target super-admins, explicit leave route inside the impersonated session, surfaced in shared props (`is_impersonating`) |
| Secrets | SMTP credentials encrypted at rest (`mail_settings`); share passwords hashed; `.env.example` documents every setting without real secrets |
| Broadcast payloads | change pings only — no row data crosses a channel |

**Recommended hardening (proposed, not implemented):** enable CSP once integrations settle; narrow `trustProxies` from `'*'` to the actual proxy CIDR in production; add explicit rate limiting for OAuth callbacks and public share downloads; consider DB-level row-security as defence-in-depth for compliance-sensitive deployments.

---

## 24. Complete System Flowcharts

The requested "property lifecycle / client journey / staff verification" flows have **no implemented counterpart** in this repository (Section 2.2). The flowcharts below therefore model the lifecycles and journeys that **do** exist, using the same actors and state-transition style. Where the platform's own documentation defines how a future domain entity would behave, that target-state flow is shown separately and marked *(proposed)*.

### Diagram 3 — Entity lifecycle (implemented reference: Equipment / any workspace module entity)

```mermaid
flowchart TD
    START(["Workspace admin/editor opens module"]) --> GATE{"module enabled?<br/>(platform + workspace + parent)"}
    GATE -->|no| HIDDEN["Module hidden:<br/>no routes, no nav entry"]
    GATE -->|yes| AUTHZ{"can manage entity?<br/>(team-scoped permission)"}
    AUTHZ -->|no| FORBIDDEN["403"]
    AUTHZ -->|yes| CREATE["Create / import<br/>(workspace_id auto-stamped)"]

    CREATE --> ACTIVE["Active record<br/>(listed, searchable via trgm index)"]
    ACTIVE --> EDIT["Edit / bulk update /<br/>set cover / attach files"]
    EDIT --> ACTIVE
    ACTIVE --> TRASH{"Trash<br/>(soft delete)"}
    TRASH -->|restore| ACTIVE
    TRASH -->|"retention window<br/>(PurgeTrashedFileItems)"| PURGE["Hard delete<br/>(files cascade)"]
    TRASH -->|force delete| PURGE

    CREATE -.->|broadcast| PING1["ResourceChanged ping<br/>workspace.{id}.resources"]
    EDIT -.-> PING1
    TRASH -.-> PING1
    PURGE -.-> PING1
    PING1 --> OTHERS["Other viewers:<br/>surgical row patch or reload"]
```

### Diagram 3b — Property entity lifecycle *(proposed target state, per docs/adding-a-workspace-entity.md path)*

```mermaid
flowchart TD
    P0(["A future `properties` module<br/>would be scaffolded via make:module"]) --> P1["migration: workspace_id FK,<br/>soft deletes, trgm indexes"]
    P1 --> P2["model: BelongsToWorkspace +<br/>HasFiles + FileOwner + morph alias"]
    P2 --> P3["routes under module:properties +<br/>permission 'manage properties'"]
    P3 --> P4["Inertia pages + EntityFiles browser"]
    P4 --> P5["ResourceChanged broadcasts"]
    P5 --> P6(["Behaves exactly like Diagram 3"])
    note0["Status: NOT IMPLEMENTED.<br/>No tables, routes, permissions or pages exist.<br/>Shown only as the documented extension path."]:::note
    classDef note fill:#fff3cd,stroke:#b8860b,color:#000
```

### Diagram 4 — Member journey (implemented; the platform's "client" is the workspace member)

```mermaid
flowchart TD
    REG["Register<br/>(email + password, or OAuth)"] --> VERIFY{"Email verified?"}
    VERIFY -->|no| VERIFYPAGE["Verification notice page"] --> VERIFY
    VERIFY -->|yes| MODE{"WORKSPACES_REGISTRATION_MODE"}
    MODE -->|join_default| JOIN["Auto-join default workspace<br/>(default role from app_settings)"]
    MODE -->|create_own| ONBOARD["Workspace onboarding:<br/>create own workspace, become Admin"]
    INVITE["Invitation link<br/>/invitations/{token}"] --> HASACC{"Has account?"}
    HASACC -->|no| REG
    HASACC -->|yes| LOGIN["Log in"] --> ACCEPT["Accept membership<br/>(WorkspaceLandingController)"]
    JOIN --> APP["/app landing"]
    ONBOARD --> APP
    ACCEPT --> APP
    APP --> ONE{"Workspaces count"}
    ONE -->|single| DASH["Workspace dashboard"]
    ONE -->|multiple| PICK["Workspace picker / switcher"] --> DASH
    DASH --> USE["Use modules:<br/>Files (personal/company), Equipment,<br/>Chat, Notifications"]
    USE --> SETTINGS["Profile, 2FA, locale,<br/>notification prefs, API tokens"]
    ADMING["Admin role in this workspace"] --> MEMBERS["Manage members:<br/>invite by email, set roles, remove"]
```

### Diagram 5 — Administrative and verification workflows (implemented)

```mermaid
flowchart TD
    subgraph PlatformAdmin["Super admin (is_super_admin + Gate::before)"]
        UA["User management:<br/>create, edit, verify / unverify,<br/>ban / unban, quota, platform grants"]
        BAN{"Ban user"}
        BAN -->|"banned_at set"| BLOCK["EnsureUserIsNotBanned blocks<br/>all further requests"]
        WA["Workspace management:<br/>create, edit, status, members,<br/>attach/detach + role"]
        STATUS{"Workspace status"}
        STATUS -->|inactive| DENY["ResolveWorkspace: 403 for everyone"]
        RA["Roles & permissions CRUD<br/>(platform templates)"]
        MA["Modules: enable/disable,<br/>feature toggles, purge data"]
        BK["Backups: run / clean /<br/>download / prepare-restore"]
        MON["Monitoring: activity log,<br/>Pulse, Horizon, log-viewer,<br/>queue + broadcast health pings"]
        IMP["Impersonate user<br/>(never super-admins)"]
    end

    subgraph WorkspaceAdminRole["Workspace admin (role:Admin under team)"]
        INV["Invite members by email<br/>(tokenised, expiring)"]
        ROLES["Set member roles<br/>(Admin/Editor/User templates)"]
        WMOD["Workspace module-feature overrides"]
        CFO["Company-file administration"]
    end

    subgraph Automated["Automated verification"]
        EMAILV["Email verification<br/>(MJML VerifyEmailNotification)"]
        HEALTH["Health pings:<br/>queue round-trip, broadcast round-trip"]
        SNAP["Scheduled: trash purge,<br/>storage snapshots, digest, backup"]
    end

    INV --> EMAILV
    UA --> BAN
    HEALTH --> MON
```

### Diagram 8 — Complete end-to-end system workflow

```mermaid
flowchart TD
    subgraph Actors
        G["Guest"]
        M["Member"]
        WA2["Workspace admin"]
        SA2["Super admin"]
    end

    G -->|"register / OAuth / invitation"| AUTH["Fortify auth + verification"]
    AUTH --> M
    M -->|"/app → picker/dashboard"| WSC["Workspace context<br/>(ResolveWorkspace / BindDefaultWorkspace)"]
    WA2 --> WSC
    SA2 -->|"/admin (context inert)"| PLAT["Platform administration"]

    WSC --> MODS["Module surfaces<br/>(flags resolved)"]
    MODS --> FILES2["Files: personal / company / entity"]
    MODS --> EQ2["Equipment + categories"]
    MODS --> CHAT2["Chat"]
    MODS --> NOTIF2["Notifications"]

    FILES2 --> JOBS["Queue jobs:<br/>previews, metadata, zip"]
    EQ2 --> BCAST["ResourceChanged broadcasts"]
    CHAT2 --> MSGSENT["MessageSent broadcasts"]
    BCAST --> REVERB2["Reverb"]
    MSGSENT --> REVERB2
    JOBS --> REVERB2
    REVERB2 -->|"Echo channels<br/>(authorized)"| M
    REVERB2 --> WA2
    NOTIF2 --> MAILQ["MJML mail via queue"]
    MAILQ --> SMTP["SMTP / Mailpit"]

    PLAT --> USM["Users / roles / workspaces /<br/>modules / settings / mail /<br/>backups / storage / monitoring"]
    USM --> BCAST2["admin.resources broadcasts"]
    BCAST2 --> REVERB2

    FILES2 --> DB2[("PostgreSQL<br/>row-level tenancy")]
    EQ2 --> DB2
    CHAT2 --> DB2
    NOTIF2 --> DB2
    USM --> DB2
    WSC --> REDIS2[("Redis: cache, session, queue,<br/>permission cache")]
```

---

## 25. Module Dependency Relationships

```mermaid
flowchart LR
    AUTH[Auth] --> USERS[Users]
    USERS --> WORKSPACES[Workspaces]
    WORKSPACES --> FILES[Files]
    USERS --> FILES
    FILES --> EQUIPMENT[Equipment]
    WORKSPACES --> EQUIPMENT
    EQUIPMENT --> EQCAT[EquipmentCategory]
    WORKSPACES --> EQCAT
    MODULES[Modules] --> EQUIPMENT
    MODULES --> EQCAT
    MODULES --> FILES
    ACCESS[Access] --> WORKSPACES
    ACCESS --> USERS
    SETTINGS[Settings] --> WORKSPACES
    SETTINGS --> FILES
    USERS --> CHAT[Chat]
    USERS --> NOTIF[Notifications]
    SETTINGS --> NOTIF
    FILES --> NOTIF
    CHAT --> NOTIF
    USERS --> OPS[Operations]
    FILES --> OPS
    ACCESS --> OPS
```

Dependency facts (verified in code):

- `Users` is the root: `User` references `Workspace`, `FileItem`, `Conversation`, `Message`, notifications, media, Scout, impersonation, activity log.
- `Workspaces` depends on `Access` (Spatie registrar) and `Files` (`FileOwner`/`HasFiles`); it is referenced by `Modules`, `Files`, `Equipment`, `EquipmentCategory`, `activity_log.workspace_id`, `storage_snapshots`.
- `Files` is depended on by every file-owning module (`Equipment`), by quota middleware and by Operations dashboards.
- `Modules` gates routes for `Equipment`, `EquipmentCategory` and feature-surfaces of `Files`; it consumes `StorageUsageService` for per-module stats/purge.
- `Notifications` is consumed by `Auth` (verify/reset), `Users` (welcome/ban/messages), `Chat` (new-message alert), `Files` (storage-limit alerts) and Operations.
- `Operations` aggregates read-only views over `Users`, `Access`, `Workspaces`, `Files` and system health; it depends on nothing being writable.
- `Chat` is workspace-agnostic by design (participants, not workspace members) — a documented exception to the tenant pattern.

---

## 26. Integration Architecture

| Integration | Direction | Mechanism | Toggle |
| --- | --- | --- | --- |
| Google / GitHub OAuth | inbound auth | Socialite redirect/callback; `users.provider(_id)` columns | `config/socialite.php` + provider flags (runtime-safe: routes always registered, controller 404s disabled providers) |
| SMTP (or Mailpit in dev) | outbound mail | `mail_settings` encrypted transport, per-locale MJML templates | `/admin/mail` |
| Reverb | realtime push | Broadcasting channels | `BROADCAST_CONNECTION=reverb` |
| Gotenberg | document conversion | HTTP from queue jobs | container |
| Sentry | error telemetry | exception integration | `config/sentry.php` |
| Pulse / Horizon / log-viewer | internal observability | embedded admin surfaces | always on |
| Scout search backend | optional external index | driver `database`/`collection` default; Meilisearch/Algolia possible but PII-guarded (email excluded) | `SCOUT_DRIVER` |
| spatie backup target | filesystem | `config/backup.php` | `/admin/backups` |

No payment, mapping-API, SMS or third-party property-data integrations exist.

---

## 27. Deployment Architecture

```mermaid
flowchart LR
    LB["TLS terminator /<br/>load balancer (upstream)"] -->|"X-Forwarded-*"| APPC["app container:<br/>nginx :80 → php-fpm,<br/>Vite assets, Reverb :8080"]
    APPC --> PGC[("postgres container/volume")]
    APPC --> RDC[("redis container/volume")]
    APPC --> GOTC["gotenberg container"]
    APPC --> MAIL["SMTP upstream<br/>(Mailpit in dev)"]
    SUP["supervisor:<br/>horizon, reverb,<br/>schedule:work,<br/>(inertia-ssr opt-in)"] -.-> APPC
    BACKUPS["spatie backup →<br/>configured filesystem"] -.-> APPC
```

- Single-host Docker compose topology (Section 7.1); `make build` is the full bring-up path; production hardening steps (config/route/view caching, OPcache `validate_timestamps=0`, JIT) are documented in the Dockerfile/AGENTS.md.
- `APP_URL` is authoritative for absolute URLs; proxies must forward `$host` correctly (bundled `fastcgi_params` behaviour documented).
- No CI/CD pipeline beyond GitHub Actions **tests** exists; deployment automation is out of scope of the repository (recommendation in Section 28).

---

## 28. Architectural Limitations and Recommendations

### 28.1 Current limitations (evidence-based)

1. **No business domain beyond the demo modules.** Everything is generic platform; the only workspace-scoped business entities are the Equipment references, explicitly marked deletable (`AGENTS.md`: "deletable wholesale").
2. **No branch/district hierarchy.** Workspaces are flat tenants; role templates are per-workspace but there is no organisational tree. Any "one company, many branches" reading is a business assumption with zero schema support (also flagged in `docs/architecture/system-flow.md`).
3. **Search is shallow.** Scout runs on the `database`/`collection` driver with only `User` indexed (name-only); list search leans on pg_trgm `ILIKE`, which scales fine for moderate tables but not for large corpora.
4. **Chat is workspace-agnostic.** Participant authorization ignores workspace membership; fine for a small trusted user base, but worth revisiting if the platform hosts unrelated organisations.
5. **Single-database tenancy ceiling.** Row-level isolation is simple and safe but a per-workspace storage/compliance partition (separate schemas, BYO database, region pinning) would require real work — `config/workspaces.php` hard-codes one central connection.
6. **No deployment pipeline**, no IaC, and `trustProxies('*')` + CSP-off are pragmatic dev defaults that must be tightened per environment.
7. **`workspaces.data` JSON blob** carries ad-hoc workspace state without schema guarantees (profile columns were added for workspaces in April 2026 and dropped again in May 2026 — see Section 29).

### 28.2 Recommendations

1. **Naming decision first.** Either (a) rename the repository/branding to reflect the actual platform, or (b) commit to the property-management product and start with the extension path below. The current name promises content the repo does not contain.
2. **Add the property domain via the documented path** (Section 28.3) rather than a bespoke design — it inherits tenancy, files, flags, broadcasting, quotas and tests for free.
3. Introduce a **`Form Request` convention** beyond the two admin ones as domain controllers grow (the codebase currently validates inline).
4. Consider **team-scoped chat** or a workspace-membership assertion in `ChatController` if cross-tenant conversations become a concern.
5. Wire **deployment automation** (image build + migrate + zero-downtime restart) to match the maturity of the test pipeline.
6. Enable **CSP** and narrow **trusted proxies** for production configs.
7. If large media volumes are expected, evaluate an **S3-compatible disk** (`config/filesystems.php` already abstracts this) so preview jobs and downloads do not compete with web workers.

### 28.3 Target state: adding a property domain *(proposed — uses only the platform's own documented extension path)*

`docs/adding-a-workspace-entity.md` + `AGENTS.md` + the `make:module` scaffolder define the exact, already-supported recipe. A `properties` domain would consist of:

1. **Migration** — `properties` table: `id`, `workspace_id` FK cascade, descriptive columns, optional `property_category_id` FK `nullOnDelete` (mirroring `equipment_categories`), `cover_file_item_id` FK `nullOnDelete`, `softDeletes()`, `(workspace_id, name)` index (+ trigram index in the driver-guarded performance migration).
2. **Model** — `App\Domains\Properties\Models\Property` using `BelongsToWorkspace` (auto scope + stamp), `HasFiles` (+ optional `HasFileQuota`), implementing `FileOwner` (`canManageFiles` delegated to `Workspace::canManageProperties`-style team-scoped checks), `LogsActivity`, `SoftDeletes`.
3. **Morph map + registry** — alias `'properties'` in `AppServiceProvider`, entry in `config('files.allowed_owner_types')`, seeder row in `ModuleSeeder` (capabilities `files: true, log: true`), permission `manage properties` added to the seeder and granted to Admin/Editor.
4. **Routes + controller** — a `module:properties` group in `routes/workspace.php` mirroring Equipment (index/store/show/update/destroy/bulk/trash/export/live-row), with `broadcastResourceChanged` after every mutation.
5. **Frontend** — `resources/js/Pages/Properties/*` (Index/Show/Trash) on the Command design system, `useLiveList` surgical updates, `EntityFiles` browser for documents, sidebar entry gated by `useModuleFeatures`.
6. **Tests** — Pest feature tests mirroring `tests/Feature/Equipment*`, including tenant-isolation assertions.

This yields: property registration → documents/images → categorisation → workspace-scoped visibility → trash/retention → admin purge — i.e. the platform's own "property lifecycle". Anything beyond that (public listings, viewing requests, applications, leases, rent, payments) has **no documented design anywhere in the repository** and is deliberately **not** specified in this document; it would be net-new product work requiring its own requirements and architecture decisions.

---

## 29. Recorded Inconsistencies and Evidence Conflicts

Recorded, not silently resolved. Where sources conflict, the strongest evidence is named.

| # | Inconsistency / note | Sources | Resolution & strongest evidence |
| --- | --- | --- | --- |
| 1 | **Repository name vs content.** `property_management_system` contains a generic workspace platform; no property domain exists. | repo name; `composer.json` (`ekstremedia/laravel-starter-kit`); `README.md`; `docs/architecture/system-flow.md` ("no property entities exist") | Treat repo name as aspirational/placeholder. Strongest evidence: migrations + routes (absence is provable); the project's own audit docs agree. |
| 2 | **`Tenant` → `Workspace` rename residue.** Morph map maps the legacy string `'App\\Models\\Tenant'` to `Workspace`; `file_items.owner_type` rows for company files still store that legacy string. | `AppServiceProvider::boot` comment; `2026_04_25` migration backfill | Intentional compatibility shim, documented in code. Strongest evidence: `Relation::morphMap` block. Code must compare with `getMorphClass()`, never `Model::class`. |
| 3 | **`file_items.user_id` semantics drift.** Originally "owner"; after the polymorphic-owner migration it means "uploader/creator" while `owner_type/owner_id` means "owner". | original migration vs `2026_04_25_100000` header comment | Current semantics are authoritative (migration comment + `User::uploadedFiles()` docblock). |
| 4 | **Workspace profile columns added then dropped.** `2026_04_25_100001_add_profile_fields_to_workspaces_table` was reversed by `2026_05_30_010000_drop_profile_fields_from_workspaces_table`. | migration pair | Abandoned direction; workspaces keep only `data` JSON. Strongest evidence: migration sequence order. |
| 5 | **"Company" vs "workspace" vocabulary.** Feature flags and permissions say `company files` while the entity is `Workspace` (and historically `Tenant`). | seeders, routes, `workspaces.company_files_enabled` | Purely lexical; `company` = the workspace-shared area. Strongest evidence: `CompanyFileController` operating on `Workspace`. |
| 6 | **`ConnectionName` pin "vestigial".** `User::getConnectionName()` returns the central connection while commenting there is no per-request swap. | `User.php` comment; `config/workspaces.php` | Harmless defensive pin; the comment is accurate. |
| 7 | **Chat alerts not persisted.** `NewChatMessageNotification` is broadcast-only while the notifications subsystem is DB+mail everywhere else. | `AGENTS.md` explicit instruction ("don't 'fix' it"); `ChatController` | Documented deliberate decision; treat as binding. |
| 8 | **Two "home" routes.** `/` (Welcome) and `/home` (HomeController "Min side") plus `/app` landing. | `routes/web.php` | Intentional: marketing page, authenticated overview, post-login landing respectively. |
| 9 | **Central vs workspace route shadows.** `/profile`, `/notifications` etc. exist both centrally and under workspace scope; the central registration wins by order. | `bootstrap/app.php` comment; `routes/web.php` | Documented "harmless shadows" — the mount-order comment is the strongest evidence. |
| 10 | **`docs/architecture/*` audit docs vs code.** They match the audited commit closely, including the absence findings; no conflicts found during this inspection. | commit `5de2d37`; this document's verification pass | Consistent; this document supersedes them only by adding depth, not by contradicting them. |

---

## 30. Glossary

| Term | Meaning in this codebase |
| --- | --- |
| **Workspace** | The tenant: a slug-addressed container of members, roles, files and modules. Not a branch — no such semantics exist in code. |
| **Workspace context** | Per-request activation of a workspace by `WorkspaceContext` (singleton); drives the global scope and the Spatie team id. |
| **Super admin** | Platform flag `users.is_super_admin` bypassing all gates; not a Spatie role. |
| **Team (Spatie)** | Spatie Permission's team feature, repurposed so `team_id` = workspace id for per-workspace roles. |
| **Module** | An optional domain feature registered in `modules`, gated by layered flags; Equipment is the reference implementation. |
| **Capability / feature** | Capability = what a module's code ships (ceiling); feature = a runtime toggle clamped to capabilities. |
| **`FileOwner`** | Contract allowing any model to own a `file_items` tree (User, Workspace, Equipment today). |
| **Personal / company scope** | `file_items.scope`: user-private tree vs workspace-shared tree; `company_file_links` bridges them. |
| **`ResourceChanged`** | Generic queued broadcast `{resource, action, id}` consumed by the frontend live-update composables. |
| **live-row endpoint** | Small authorized JSON action returning one row in the exact index shape, enabling surgical single-row updates. |
| **Command** | The in-house token-driven design system (`resources/js/Components/Command/` + `tokens.css`). |
| **Morph map** | `Relation::morphMap()` aliases so polymorphic `*_type` columns stay stable across refactors. |
| **Mailpit** | Dev-only SMTP capture UI. |
| **Gotenberg** | Container service converting PDF/Office documents to images for previews. |
| **`public_id`** | Non-enumerable UUID used in profile URLs instead of numeric IDs. |
| **Impersonation** | lab404/impersonate session takeover, super-admin-only. |

---

## 31. Source References and Implementation Evidence

**Documentation cross-referenced:** `README.md`, `AGENTS.md`, `docs/adding-a-workspace-entity.md`, `docs/frontend-architecture.md`, `docs/realtime-and-broadcasting.md`, `docs/architecture/{system-flow,database-schema,class-diagram,sequence-diagrams}.md`, `CHANGELOG.md`, `SECURITY.md`, `CONTRIBUTING.md`.

**Backend structure & lifecycle:** `bootstrap/app.php`, `routes/web.php`, `routes/workspace.php`, `routes/channels.php`, `app/Providers/AppServiceProvider.php`, `bootstrap/providers.php`, `app/Http/Middleware/*`, `app/Support/{Events/ResourceChanged.php,Concerns/BroadcastsResourceChanges.php}`.

**Auth & access:** `app/Domains/Auth/**` (FortifyServiceProvider, actions, responses, Socialite), `app/Domains/Access/**`, `app/Domains/Users/Models/User.php`, `config/{auth,fortify,permission,sanctum,socialite}.php`, `database/seeders/RoleAndPermissionSeeder.php`.

**Tenancy:** `app/Domains/Workspaces/**` (Workspace, BelongsToWorkspace, WorkspaceContext, ResolveWorkspace, BindDefaultWorkspace, WorkspaceMembership, invitations), `config/workspaces.php`, `database/migrations/2019_09_15_000010*`, `2026_04_16_195151*`, `2026_05_29_120000*`.

**Database:** all 45 migrations in `database/migrations/` (detailed in Section 9.2), `database/seeders/{User,Workspace,Module,EmailTemplate,Equipment,EquipmentCategory}Seeder.php`, `config/database.php`.

**Files & media:** `app/Domains/Files/**` (models, contracts, concerns, controllers, jobs, services, policies, resources, console), `config/files.php`, `config/media-library.php`.

**Modules & flags:** `app/Domains/Modules/**`, `database/seeders/ModuleSeeder.php`, `config/{equipment,equipment_category,dashboard}.php`.

**Notifications & mail:** `app/Domains/Notifications/**`, `config/mail-templates.php`, `config/{mail,mail-templates}.php`.

**Chat:** `app/Domains/Chat/**`, `config/chat.php`.

**Operations & settings:** `app/Domains/Operations/**`, `app/Domains/Settings/**`, `config/{backup,pulse,horizon,sentry,log-viewer,laravel-impersonate}.php`.

**Frontend:** `resources/js/app.ts`, `ssr.ts`, `bootstrap.ts`, `Layouts/*`, `Pages/**` (inventory in 15.4), `Components/Command/*`, `Components/{Files,Chat,Equipment,Admin,Dashboard}/*`, `composables/*`, `stores/notifications.ts`, `i18n/{en,no}.ts`, `types/*`, `resources/css/tokens.css`, `vite.config.ts`, `tsconfig.json`, `vitest.config.ts`.

**Infrastructure & QA:** `Dockerfile`, `docker-compose.yml`, `docker/`, `Makefile`, `.env.example`, `.env.testing`, `phpunit.xml`, `phpstan.neon`, `.github/workflows/tests.yml`, `.github/dependabot.yml`, `.husky/`, `tests/**` (50+ Pest feature files including tenant-scope, gate, broadcast-channel and module suites; `tests/frontend/**` Vitest).

**Verification method for this document:** every implemented/partial/not-found classification above was checked against the actual file tree at commit `5de2d373` — migrations were read (not just named), the full `routes/*` were traced to controllers, middleware registrations were traced from `bootstrap/app.php`, models were read for relationships and global scopes, seeders were read for the permission/role/module ground truth, and the repository's own architecture audit docs were used as cross-references rather than as proof of implementation.
