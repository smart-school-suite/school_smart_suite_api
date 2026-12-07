<?php

namespace App\Constant\Authorization\Permissions\Exam;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class ExamTimetablePermissions extends PermissionGroup
{
    protected const RESOURCE = 'exam_timetable';
    protected const LABEL = 'Exam Timetables';
    protected const MODULE = PermissionModules::EXAMS;
    protected const DESCRIPTION = 'Exam timetables, their versions, joint-course exam slots and invigilators.';
    protected const DETAILS = [
        self::CREATE => ['Create', 'Generate exam timetables and create versions.'],
        self::UPDATE => ['Update', 'Edit exam timetable slots, apply solutions, activate a version and assign invigilators.'],
    ];

    public const VIEW = 'exam_timetable.view';
    public const CREATE = 'exam_timetable.create';
    public const UPDATE = 'exam_timetable.update';
    public const DELETE = 'exam_timetable.delete';
}
