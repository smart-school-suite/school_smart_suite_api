<?php

namespace App\Constant\Authorization\RoleDefination;

use App\Constant\Authorization\Builder\RoleBuilder;
use App\Constant\Authorization\Roles\AppAdminRoles;
use App\Constant\System\Guards;

class AppAdminRoleDef
{
    public static function all(): array
    {
        return [
            RoleBuilder::make(
                AppAdminRoles::APP_SUPER_ADMIN,
                "Platform Super Admin",
                "Full control of the SSS platform.",
                Guards::APP_ADMIN
            ),
            RoleBuilder::make(
                AppAdminRoles::APP_ADMIN,
                "Platform Admin",
                "Operates the SSS platform.",
                Guards::APP_ADMIN
            ),
        ];
    }
}
