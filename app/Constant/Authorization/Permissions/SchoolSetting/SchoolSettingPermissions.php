<?php

namespace App\Constant\Authorization\Permissions\SchoolSetting;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class SchoolSettingPermissions extends PermissionGroup
{
    protected const RESOURCE = 'school_setting';
    protected const LABEL = 'School Settings';
    protected const MODULE = PermissionModules::ADMINISTRATION;
    protected const DESCRIPTION = 'The branch\'s configuration settings.';

    public const VIEW = 'school_setting.view';
    public const UPDATE = 'school_setting.update';
}
