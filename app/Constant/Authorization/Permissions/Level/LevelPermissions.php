<?php

namespace App\Constant\Authorization\Permissions\Level;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class LevelPermissions extends PermissionGroup
{
    protected const RESOURCE = 'level';
    protected const LABEL = 'Levels';
    protected const MODULE = PermissionModules::ACADEMICS;
    protected const DESCRIPTION = 'The education levels the school offers.';

    public const VIEW = 'level.view';
    public const CREATE = 'level.create';
    public const UPDATE = 'level.update';
    public const DELETE = 'level.delete';
}
