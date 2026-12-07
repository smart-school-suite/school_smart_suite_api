<?php

namespace App\Constant\Authorization\Permissions\SchoolEvent;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class SchoolEventPermissions extends PermissionGroup
{
    protected const RESOURCE = 'school_event';
    protected const LABEL = 'School Events';
    protected const MODULE = PermissionModules::COMMUNICATION;
    protected const DESCRIPTION = 'School events, their images and statistics.';

    public const VIEW = 'school_event.view';
    public const CREATE = 'school_event.create';
    public const UPDATE = 'school_event.update';
    public const DELETE = 'school_event.delete';
}
