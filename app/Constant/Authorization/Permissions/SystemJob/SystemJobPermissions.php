<?php

namespace App\Constant\Authorization\Permissions\SystemJob;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class SystemJobPermissions extends PermissionGroup
{
    protected const RESOURCE = 'system_job';
    protected const LABEL = 'Background Jobs';
    protected const MODULE = PermissionModules::ADMINISTRATION;
    protected const DESCRIPTION = 'Background jobs such as imports, and their errors.';

    public const VIEW = 'system_job.view';
    public const DELETE = 'system_job.delete';
}
