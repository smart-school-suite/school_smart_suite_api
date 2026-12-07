<?php

namespace App\Constant\Authorization\Roles;

class AppAdminRoles
{
    public const APP_SUPER_ADMIN = "appSuperAdmin";
    public const APP_ADMIN = "appAdmin";

    public static function all(): array
    {
        return [
            self::APP_SUPER_ADMIN,
            self::APP_ADMIN,
        ];
    }
}
