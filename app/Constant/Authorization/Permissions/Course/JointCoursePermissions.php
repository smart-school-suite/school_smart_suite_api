<?php

namespace App\Constant\Authorization\Permissions\Course;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class JointCoursePermissions extends PermissionGroup
{
    protected const RESOURCE = 'joint_course';
    protected const LABEL = 'Joint Courses';
    protected const MODULE = PermissionModules::ACADEMICS;
    protected const DESCRIPTION = 'Courses taught jointly to several specialties, and their slot preferences.';

    public const VIEW = 'joint_course.view';
    public const CREATE = 'joint_course.create';
    public const UPDATE = 'joint_course.update';
    public const DELETE = 'joint_course.delete';
}
