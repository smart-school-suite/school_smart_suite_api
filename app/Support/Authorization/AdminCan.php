<?php

namespace App\Support\Authorization;

use App\Http\Middleware\Authorization\AuthorizeAdminPermission;
use App\Http\Middleware\Authorization\AuthorizePlatformAdmin;

/**
 * Builds route middleware for permission checks, so routes name permissions
 * by their constants:
 *
 *   ->middleware(AdminCan::of(StudentPermissions::VIEW))
 *
 * of()       A school administrator must hold one of the permissions. Other
 *            users (teachers, students, parents) are not affected: what they
 *            may do is decided where it is today.
 * only()     The same, and nobody but a school administrator may call it.
 * platform() Only a platform (SSS) administrator may call it.
 * anyone()   Any signed-in user may call it: their own account, notifications,
 *            or data every school shares. Marks the decision explicitly, so
 *            RoutePermissionCoverageTest can tell it from a forgotten check.
 */
final class AdminCan
{
    public static function of(string ...$permissions): string
    {
        return AuthorizeAdminPermission::ALIAS . ':' . implode(',', $permissions);
    }

    public static function only(string ...$permissions): string
    {
        return AuthorizeAdminPermission::ALIAS . ':' . implode(',', [AuthorizeAdminPermission::ADMINS_ONLY, ...$permissions]);
    }

    public static function anyone(): string
    {
        return AuthorizeAdminPermission::ALIAS;
    }

    public static function platform(): string
    {
        return AuthorizePlatformAdmin::ALIAS;
    }
}
