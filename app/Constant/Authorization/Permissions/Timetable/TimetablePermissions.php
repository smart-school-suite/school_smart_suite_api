<?php

namespace App\Constant\Authorization\Permissions\Timetable;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class TimetablePermissions extends PermissionGroup
{
    protected const RESOURCE = 'timetable';
    protected const LABEL = 'Semester Timetables';
    protected const MODULE = PermissionModules::TIMETABLES;
    protected const DESCRIPTION = 'Semester timetables, their versions, joint-course timetables and period durations.';
    protected const DETAILS = [
        self::CREATE => ['Create', 'Generate timetables and create timetable versions.'],
        self::UPDATE => ['Update', 'Edit timetable slots, apply suggested solutions and activate a timetable version.'],
    ];

    public const VIEW = 'timetable.view';
    public const CREATE = 'timetable.create';
    public const UPDATE = 'timetable.update';
    public const DELETE = 'timetable.delete';
}
