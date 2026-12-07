<?php

namespace App\Constant\Authorization\Permissions\Course;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class CoursePermissions extends PermissionGroup
{
    protected const RESOURCE = 'course';
    protected const LABEL = 'Courses';
    protected const MODULE = PermissionModules::ACADEMICS;
    protected const DESCRIPTION = 'Courses and their semester and specialty placement.';

    public const VIEW = 'course.view';
    public const CREATE = 'course.create';
    public const UPDATE = 'course.update';
    public const DELETE = 'course.delete';
}
