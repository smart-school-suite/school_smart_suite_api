# Authorization (roles and permissions)

What a school administrator may do is decided by Spatie Laravel Permission,
on the `schooladmin` guard. Which school's data they reach is decided
separately, as before: `IdentifyTenant` and the services scope every query to
the administrator's own branch.

## The pieces

| Piece | Where |
|---|---|
| Every permission, as a constant | `app/Constant/Authorization/Permissions/<Area>/<Resource>Permissions.php` |
| The list of permission groups | `app/Constant/Authorization/PermissionRegistry.php` |
| System roles and what they hold | `app/Constant/Authorization/SystemRoles.php` |
| Old `schoolAdmin.*` names and their replacements | `app/Constant/Authorization/LegacyPermissionMap.php` |
| Route checks | `App\Support\Authorization\AdminCan` |
| Super admin | `Gate::before` in `AppServiceProvider` |

An administrator's permissions are those of their roles plus those granted to
them directly. There are no "deny" permissions. Revoking a direct permission
keeps the same permission from a role; removing a role keeps direct
permissions.

- **schoolSuperAdmin** passes every check. It holds no stored permissions.
- **schoolAdmin** holds every permission except role, administrator-access,
  administrator-account and school/branch management.
- **Custom roles** belong to one branch (`roles.school_branch_id`). Their
  Spatie name is internal (`branch:<id>:<uuid>`); the name the school chose is
  `display_name`. System roles (`is_system`) cannot be edited or deleted.

Every new school's first administrator is given schoolSuperAdmin, whether
the school signs up or a branch is created. Administrators who existed
before checks were enforced were backfilled once by the migration
`2026_12_07_090200_give_roleless_school_admins_their_access`:

- Each branch without a super admin got its earliest administrator as one.
- Other administrators with no role and no direct permission got schoolAdmin.

## Who controls what

There are two owners of data, and the line between them is enforced:

- **School data** is anything with a `school_branch_id` or `school_id`
  column. That school's administrators manage it, in their own branch only,
  with the permissions above.
- **Platform data** is shared by every school: countries, genders, levels,
  exam types, letter grades, announcement and event tags, plans, features,
  payment methods, timetable rules and the like. Schools can read it but never
  change it. Only SSS platform (app) administrators can, through
  `AdminCan::platform()`. Not even a school super admin can change it.

`App\Constant\Authorization\DataOwnership` declares the owner of every table
without a school column. `DataOwnershipTest` fails in these cases:

- A new table has no school column and is not declared there.
- A write route of a platform controller can be called by a school.
- A platform-only route serves school data.

`IdentifyTenant` lets platform administrators through without a current
school, since they belong to none.

## Protecting a route

Every route behind `auth:sanctum` must state who may call it.
`RoutePermissionCoverageTest` fails otherwise.

```php
use App\Support\Authorization\AdminCan;
use App\Constant\Authorization\Permissions\Student\StudentPermissions;

Route::get('/', [StudentController::class, 'getStudents'])
    ->middleware(AdminCan::of(StudentPermissions::VIEW));
```

- `AdminCan::of(A, B)`: a school administrator needs A or B. Teachers and
  students pass through to the controller unchanged, as before.
- `AdminCan::only(A)`: the same, and nobody but a school administrator may call it.
- `AdminCan::anyone()`: any signed-in user, such as for their own account or notifications.
- `AdminCan::platform()`: SSS platform administrators only.

Use the permission for the business capability, not the URL. For example,
every way of changing a student uses `student.update`.

## Adding a permission

1. Add a constant to the resource's group class. Add a `DETAILS` entry for it,
   with its label and description.
2. For a new resource, create a group class and add it to
   `PermissionRegistry::GROUPS`.
3. Deploy. `PermissionSeeder` creates the permission. The `schoolAdmin` role
   gets it unless it is listed in `SystemRoles::SCHOOL_ADMIN_EXCLUDED`.

Never rename a permission that is already deployed. Add the old name to
`LegacyPermissionMap`, and the sync moves every role and grant to the new one.

## Sync

```bash
php artisan permissions:sync          # what PermissionSeeder runs on every deploy
php artisan permissions:sync --prune  # also delete permissions the registry no longer has
```

The sync does the following:

- Creates or updates registry permissions.
- Moves legacy permissions to their replacements.
- Marks the system roles and keeps their permissions current.
- Lists orphaned permissions.

A second run changes nothing. Orphans are deleted only with `--prune`.

## Management API

All of these are for school administrators only, under `api/v1`. Changes are
recorded in `rbac_audit_logs` (`GET role/audit-log`).

| | |
|---|---|
| `GET permission/registry` | every permission, grouped by module and resource |
| `GET permission/me` | the signed-in administrator's effective permissions |
| `GET/POST/DELETE role`, `role/{id}` | the branch's roles |
| `GET/PUT/POST role/{id}/permissions`, `POST role/{id}/permissions/remove` | a role's permissions: replace, add or remove |
| `GET/POST role/school-admins/{id}`, `POST role/school-admins/{id}/remove` | an administrator's roles |
| `GET/POST permission/school-admin/{id}`, `POST permission/school-admin/{id}/revoke` | direct permissions |
| `GET permission/school-admin/{id}/effective` | everything they may do, with each permission's source |

The API guards against privilege escalation. An administrator cannot:

- Change their own access.
- Grant a permission they do not hold.
- Assign or remove the super admin role, unless they are a super admin.
- Change a super admin's access, unless they are a super admin.
- Remove the last super admin of a branch.

## Tests

Feature tests sign in as administrators with no roles, and pass every check
(`Tests\TestCase::$enforcePermissions`). Tests about access set the flag to
`true`. See `tests/Feature/Authorization`.
