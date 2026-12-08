# Branch — the organisational foundation (Phase 1)

The job story, the design decisions, and the schema for the Branch module.
Built exactly like the reference lean module (`EquipmentCategory`): workspace-scoped,
no file ownership, activity Log, module-registry row.

## Job story

> As a workspace **Admin** of Housing_4_Raajje
> I want to define the physical branches (Malé, Hulhumalé, Villingili) and attach
> staff and a manager to each
> so that every later phase (units, tenants, bookings, maintenance) can always ask
> *"which branch does this belong to, and who runs it?"*

## Preflight decisions

| Question | Decision |
| --- | --- |
| Model name / alias / slug | `Branch` in `App\Domains\Branches\Models`, morph alias `branch`, module key `branch`, URL segment `/branches` |
| Workspace → Branch | Row-level tenancy: `branches.workspace_id` FK → `workspaces` + the `BelongsToWorkspace` trait. A branch is never global — every branch belongs to exactly one workspace. |
| Branch → User (staff) | Many-to-many via the `branch_user` pivot. A staff member must already be a member of the branch's workspace. |
| Branch manager | A single nullable `branches.manager_id` → `users`. The manager **must** be an assigned staff member; assigning a manager who isn't on the pivot auto-attaches them first. Clearing the manager nulls the column but keeps them as staff. |
| Manager responsibilities | Point of contact for the branch. (Still only data at this phase — responsibilities get teeth in later phases when branches own work orders / bookings.) |
| Branch-level access rules | **View**: any workspace member (membership is already enforced by `ResolveWorkspace`; super-admins bypass). **Manage** (create / edit / archive / delete / staff / manager): the `manage branches` permission, seeded to workspace **Admin** and **Editor** roles, mirroring `manage equipment`. |
| Archiving | `is_active = false`. Archived branches stay in the list (badge + `?status=` filter) so links and history survive. Archive is the expected lifecycle for a closed branch. |
| Deletion | Hard delete only — no `SoftDeletes`. A branch is organisational metadata; deleting cascades its pivot rows. The UI warns before deleting. |
| Slug | Generated from the name on create (`Str::slug`, so `Malé` → `male`), unique per workspace, **immutable** after creation (rename keeps the slug). |
| Activity log | Log name `branch` (module capability `log: true`). Created / updated / deleted are audited. |
| Live updates | Every mutation broadcasts `ResourceChanged` for the `branches` resource via `BroadcastsResourceChanges` (controller-call, never observers). |

## Schema

### `branches`

| Column | Type | Notes |
| --- | --- | --- |
| id | bigint PK | |
| workspace_id | bigint FK → `workspaces` | `cascadeOnDelete` |
| name | string(120) | required; unique per workspace |
| slug | string(120) | required; unique per workspace; immutable |
| address | string(255) NULL | optional |
| is_active | boolean | default `true`; archive = `false` |
| manager_id | bigint NULL FK → `users` | `nullOnDelete` |
| timestamps | | no `softDeletes()` by design |

Indexes: `unique(workspace_id, slug)`, `unique(workspace_id, name)`,
`index(workspace_id, is_active)`, `index(manager_id)`.

### `branch_user`

| Column | Type | Notes |
| --- | --- | --- |
| branch_id | bigint FK → `branches` | `cascadeOnDelete` |
| user_id | bigint FK → `users` | `cascadeOnDelete` |
| timestamps | | assignment moment |

Keys: `primary(branch_id, user_id)`, `index(user_id)` for the reverse
"which branches is this user assigned to?" lookup.

### Foreign-key deletion behaviour

- Workspace deleted → its branches die (cascade); pivot rows die with them.
- User deleted → `manager_id` nulls out (branch survives); pivot rows cascade.
- Branch deleted → assignments cascade with it (why the UI prefers archiving).

## Routes (`module:branch` gated, per-request — route-cache safe)

| Verb | Path | Name |
| --- | --- | --- |
| GET | `/branches` | `branches.index` |
| POST | `/branches` | `branches.store` |
| GET | `/branches/{branch}/live-row` | `branches.live-row` |
| GET | `/branches/{branch}` | `branches.show` |
| PUT | `/branches/{branch}` | `branches.update` |
| PATCH | `/branches/{branch}/archive` | `branches.archive` |
| PATCH | `/branches/{branch}/activate` | `branches.activate` |
| DELETE | `/branches/{branch}` | `branches.destroy` |
| POST | `/branches/{branch}/staff` | `branches.staff.store` |
| DELETE | `/branches/{branch}/staff/{user}` | `branches.staff.destroy` |
| PATCH | `/branches/{branch}/manager` | `branches.manager.update` |

All workspace-scoped (`/w/{workspace}/branches` when tenancy is on). Cross-workspace
branch ids 404 (`assertBelongs`); non-members 403 at the middleware.

## Seeding — initial organisation data

`BranchSeeder` (wired into `DatabaseSeeder` after `ModuleSeeder`) creates the three
Housing_4_Raajje branches in the default workspace, idempotent
(`firstOrCreate` on `workspace_id + slug`): **Malé**, **Hulhumalé**, **Villingili**.
