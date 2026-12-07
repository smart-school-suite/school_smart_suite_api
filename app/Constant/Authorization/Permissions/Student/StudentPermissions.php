<?php

namespace App\Constant\Authorization\Permissions\Student;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class StudentPermissions extends PermissionGroup
{
    protected const RESOURCE = 'student';
    protected const LABEL = 'Students';
    protected const MODULE = PermissionModules::PEOPLE;
    protected const DESCRIPTION = 'Student records: admissions, profiles, status changes, dropouts and imports.';

    public const VIEW = 'student.view';
    public const CREATE = 'student.create';
    public const UPDATE = 'student.update';
    public const DELETE = 'student.delete';
}
