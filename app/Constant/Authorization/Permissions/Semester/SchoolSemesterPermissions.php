<?php

namespace App\Constant\Authorization\Permissions\Semester;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class SchoolSemesterPermissions extends PermissionGroup
{
    protected const RESOURCE = 'school_semester';
    protected const LABEL = 'School Semesters';
    protected const MODULE = PermissionModules::ACADEMICS;
    protected const DESCRIPTION = 'Semesters the school runs within each academic year.';

    public const VIEW = 'school_semester.view';
    public const CREATE = 'school_semester.create';
    public const UPDATE = 'school_semester.update';
    public const DELETE = 'school_semester.delete';
}
