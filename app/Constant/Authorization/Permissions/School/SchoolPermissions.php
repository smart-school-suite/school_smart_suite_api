<?php

namespace App\Constant\Authorization\Permissions\School;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class SchoolPermissions extends PermissionGroup
{
    protected const RESOURCE = 'school';
    protected const LABEL = 'School & Branches';
    protected const MODULE = PermissionModules::ADMINISTRATION;
    protected const DESCRIPTION = 'The school\'s profile, logo and branches.';
    protected const DETAILS = [
        self::UPDATE => ['Update', 'Edit the school and branch profile and logo.'],
        self::MANAGE_BRANCHES => ['Manage branches', 'Create and delete school branches.'],
        self::DELETE => ['Delete school', 'Delete the school.'],
    ];

    public const VIEW = 'school.view';
    public const UPDATE = 'school.update';
    public const MANAGE_BRANCHES = 'school.manage_branches';
    public const DELETE = 'school.delete';
}
