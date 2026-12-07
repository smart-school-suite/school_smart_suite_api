<?php

namespace App\Constant\Authorization\Permissions\Exam;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class ExamResultPermissions extends PermissionGroup
{
    protected const RESOURCE = 'exam_result';
    protected const LABEL = 'Exam Results';
    protected const MODULE = PermissionModules::EXAMS;
    protected const DESCRIPTION = 'Exam results, standings and evaluation progress.';
    protected const DETAILS = [
        self::PUBLISH => ['Publish', 'Publish exam results to students.'],
    ];

    public const VIEW = 'exam_result.view';
    public const PUBLISH = 'exam_result.publish';
}
