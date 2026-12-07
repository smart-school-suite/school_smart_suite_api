<?php

namespace App\Constant\Authorization\Permissions\Exam;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class ExamPermissions extends PermissionGroup
{
    protected const RESOURCE = 'exam';
    protected const LABEL = 'Exams';
    protected const MODULE = PermissionModules::EXAMS;
    protected const DESCRIPTION = 'Exams, their candidates and their grading configuration.';

    public const VIEW = 'exam.view';
    public const CREATE = 'exam.create';
    public const UPDATE = 'exam.update';
    public const DELETE = 'exam.delete';
}
