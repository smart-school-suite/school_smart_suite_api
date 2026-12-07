<?php

namespace App\Constant\Authorization\Permissions\Resit;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class ResitTimetablePermissions extends PermissionGroup
{
    protected const RESOURCE = 'resit_timetable';
    protected const LABEL = 'Resit Timetables';
    protected const MODULE = PermissionModules::EXAMS;
    protected const DESCRIPTION = 'Resit timetables, their versions, joint-course resit slots and invigilators.';
    protected const DETAILS = [
        self::CREATE => ['Create', 'Generate resit timetables and create versions.'],
        self::UPDATE => ['Update', 'Edit resit timetable slots, apply solutions, activate a version and assign invigilators.'],
    ];

    public const VIEW = 'resit_timetable.view';
    public const CREATE = 'resit_timetable.create';
    public const UPDATE = 'resit_timetable.update';
    public const DELETE = 'resit_timetable.delete';
}
