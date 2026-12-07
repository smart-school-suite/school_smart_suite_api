<?php

namespace App\Constant\Authorization\Permissions\Hall;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class HallPermissions extends PermissionGroup
{
    protected const RESOURCE = 'hall';
    protected const LABEL = 'Halls';
    protected const MODULE = PermissionModules::ACADEMICS;
    protected const DESCRIPTION = 'Lecture and exam halls, and which specialties use them.';

    public const VIEW = 'hall.view';
    public const CREATE = 'hall.create';
    public const UPDATE = 'hall.update';
    public const DELETE = 'hall.delete';
}
