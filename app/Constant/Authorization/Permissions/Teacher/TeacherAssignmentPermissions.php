<?php

namespace App\Constant\Authorization\Permissions\Teacher;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class TeacherAssignmentPermissions extends PermissionGroup
{
    protected const RESOURCE = 'teacher_assignment';
    protected const LABEL = 'Teacher Assignments';
    protected const MODULE = PermissionModules::PEOPLE;
    protected const DESCRIPTION = 'Which specialties and courses teachers handle, and when they are available to teach.';
    protected const DETAILS = [
        self::MANAGE => ['Manage', 'Assign and remove teacher specialties and courses, and record teacher availability.'],
    ];

    public const VIEW = 'teacher_assignment.view';
    public const MANAGE = 'teacher_assignment.manage';
}
