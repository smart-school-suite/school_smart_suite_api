<?php

namespace App\Constant\Authorization\Permissions\Resit;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class ResitResultPermissions extends PermissionGroup
{
    protected const RESOURCE = 'resit_result';
    protected const LABEL = 'Resit Results';
    protected const MODULE = PermissionModules::EXAMS;
    protected const DESCRIPTION = 'Resit results and evaluation progress.';
    protected const DETAILS = [
        self::PUBLISH => ['Publish', 'Publish resit results to students.'],
    ];

    public const VIEW = 'resit_result.view';
    public const PUBLISH = 'resit_result.publish';
}
