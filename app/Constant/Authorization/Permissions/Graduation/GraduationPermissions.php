<?php

namespace App\Constant\Authorization\Permissions\Graduation;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class GraduationPermissions extends PermissionGroup
{
    protected const RESOURCE = 'graduation';
    protected const LABEL = 'Graduation';
    protected const MODULE = PermissionModules::ACADEMICS;
    protected const DESCRIPTION = 'Graduation batches, graduation eligibility and alumni.';
    protected const DETAILS = [
        self::MANAGE => ['Manage', 'Approve, block or review graduation eligibility, update graduation batches and reinstate alumni.'],
    ];

    public const VIEW = 'graduation.view';
    public const MANAGE = 'graduation.manage';
}
