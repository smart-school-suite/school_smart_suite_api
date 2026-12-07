<?php

namespace App\Constant\Authorization\Permissions\Teacher;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class TeacherPermissions extends PermissionGroup
{
    protected const RESOURCE = 'teacher';
    protected const LABEL = 'Teachers';
    protected const MODULE = PermissionModules::PEOPLE;
    protected const DESCRIPTION = 'Teacher records, accounts and imports.';

    public const VIEW = 'teacher.view';
    public const CREATE = 'teacher.create';
    public const UPDATE = 'teacher.update';
    public const DELETE = 'teacher.delete';
}
