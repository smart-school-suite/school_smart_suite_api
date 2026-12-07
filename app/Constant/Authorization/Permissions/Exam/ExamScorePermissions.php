<?php

namespace App\Constant\Authorization\Permissions\Exam;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class ExamScorePermissions extends PermissionGroup
{
    protected const RESOURCE = 'exam_score';
    protected const LABEL = 'Exam Scores';
    protected const MODULE = PermissionModules::EXAMS;
    protected const DESCRIPTION = 'Continuous assessment and exam scores of candidates.';
    protected const DETAILS = [
        self::CREATE => ['Enter', 'Enter CA and exam scores.'],
    ];

    public const VIEW = 'exam_score.view';
    public const CREATE = 'exam_score.create';
    public const UPDATE = 'exam_score.update';
    public const DELETE = 'exam_score.delete';
}
