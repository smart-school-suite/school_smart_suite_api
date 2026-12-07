<?php

namespace App\Constant\Authorization\Permissions\Promotion;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class PromotionPermissions extends PermissionGroup
{
    protected const RESOURCE = 'promotion';
    protected const LABEL = 'Student Promotion';
    protected const MODULE = PermissionModules::ACADEMICS;
    protected const DESCRIPTION = 'Promotion runs and promotion or repeat decisions for students.';
    protected const DETAILS = [
        self::MANAGE => ['Manage', 'Run, retry and cancel promotion runs, and promote or hold back students.'],
    ];

    public const VIEW = 'promotion.view';
    public const MANAGE = 'promotion.manage';
}
