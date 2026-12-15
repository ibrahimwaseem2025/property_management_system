
## Layer 1: Database
- Migration: `database/migrations/xxxx_create_{table}_table.php`
  - Include: `id`, `workspace_id` (FK to workspaces), `user_id` (FK to users, creator),
    domain-specific fields, `status` (using enum), `timestamps`, `softDeletes` if appropriate.
  - Add proper indexes (e.g., composite index on `[workspace_id, status]`).
- Factory: `database/factories/{Model}Factory.php`
- Seeder (optional): `database/seeders/{Model}Seeder.php`

## Layer 2: Domain Models & Enums
- Model: `app/Domains/{Domain}/Models/{Model}.php`
  - Use `BelongsToWorkspace` trait.
  - Define `$fillable`, `$casts`, relationships (`user()`, `workspace()`, etc.).
  - Add query scopes (e.g., `scopeActive()`, `scopeForWorkspace()`).
- Enum: `app/Domains/{Domain}/Enums/{Model}Status.php` (backed enum, string type).

## Layer 3: Business Logic / Actions
- `app/Domains/{Domain}/Actions/Create{Model}Action.php`
- `app/Domains/{Domain}/Actions/Update{Model}Action.php`
- `app/Domains/{Domain}/Actions/Delete{Model}Action.php`
  - Wrap writes in `DB::transaction()`.
  - Dispatch domain events (e.g., `ModelCreated`) for activity log / notifications.
  - Enforce business rules (quotas, state transitions, uniqueness within workspace).

## Layer 4: HTTP Validation
- `app/Domains/{Domain}/Http/Requests/Store{Model}Request.php`
- `app/Domains/{Domain}/Http/Requests/Update{Model}Request.php`
  - Define `rules()`, `messages()`, `attributes()`.
  - Implement `authorize()` using Spatie: `return $user->can('create {models}')`.

## Layer 5: Controllers & Routes
- `app/Domains/{Domain}/Http/Controllers/{Model}Controller.php`
  - Standard resource methods: `index`, `create`, `store`, `show`, `edit`, `update`, `destroy`.
  - Inject Actions and Form Requests via constructor/method injection.
  - Return `Inertia::render('{Domain}/Index', [...])` with paginated data for index.
  - Use `to_route()` with flash messages after mutations.
- Routes in `routes/web.php`:
  - Group under `auth`, `verified`, and workspace middleware.
  - Use `Route::resource('{models}', {Model}Controller::class)` with `->middleware('can:...')` 
    where appropriate.

## Layer 6: Data Serialization
- `app/Domains/{Domain}/Http/Resources/{Model}Resource.php`
- `app/Domains/{Domain}/Http/Resources/{Model}Collection.php`
  - Format dates, cast enums to labels, hide internal fields.

## Layer 7: Permissions & Policies
- Register permissions in `database/seeders/RoleAndPermissionSeeder.php`:
  - `create {models}`, `view {models}`, `update {models}`, `delete {models}`.
- `app/Domains/{Domain}/Policies/{Model}Policy.php`
  - Enforce workspace ownership: user can only modify records in their current workspace.

## Layer 8: Frontend (TypeScript + Vue 3)
- Types: `resources/js/types/{domain}.ts`
  - Export `interface {Model}`, `interface {Model}FormData`, etc.
  - Use types from `@/types` for shared types (User, Workspace, PaginatedData).
- Pages (under `resources/js/Pages/{Domain}/`):
  - `Index.vue` — DataTable (PrimeVue) with search, filters, pagination, bulk actions.
  - `Create.vue` — Form with PrimeVue inputs, Inertia `useForm`, validation error binding.
  - `Edit.vue` — Reuse form partial from Create.
  - `Show.vue` — Detail view with actions.
- Components (under `resources/js/Components/{Domain}/`):
  - `{Model}Form.vue` — shared form partial used by Create/Edit.
  - `{Model}StatusBadge.vue` — colored badge for status enum.
- Composables (if needed): `resources/js/Composables/use{Domain}.ts`

## Layer 9: Real-Time (Optional but preferred)
- Event: `app/Domains/{Domain}/Events/{Model}Changed.php` implements `ShouldBroadcast`.
- Listener updates activity log.
- Frontend: use the existing `useLiveReload` composable on the Index page so other 
  users see changes automatically via Reverb/Echo.

## Layer 10: Tests
- Backend (Pest): `tests/Feature/Domains/{Domain}/`
  - `{Model}Test.php` — covers create/update/delete, permission gates, workspace isolation.
  - `{Model}ActionTest.php` — unit tests for each Action.
- Frontend (Vitest): `tests/frontend/{Domain}/`
  - Component tests for `{Model}Form.vue` and `{Model}StatusBadge.vue`.