<?php

namespace App\Constant\Authorization\Permissions\Parent;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class ParentPermissions extends PermissionGroup
{
    protected const RESOURCE = 'parent';
    protected const LABEL = 'Parents';
    protected const MODULE = PermissionModules::PEOPLE;
    protected const DESCRIPTION = 'Parent and guardian records.';

    public const VIEW = 'parent.view';
    public const CREATE = 'parent.create';
    public const UPDATE = 'parent.update';
    public const DELETE = 'parent.delete';
}
