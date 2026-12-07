<?php

namespace App\Constant\Authorization\Permissions\Resit;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class ResitScorePermissions extends PermissionGroup
{
    protected const RESOURCE = 'resit_score';
    protected const LABEL = 'Resit Scores';
    protected const MODULE = PermissionModules::EXAMS;
    protected const DESCRIPTION = 'Scores of resit candidates.';
    protected const DETAILS = [
        self::CREATE => ['Enter', 'Enter resit scores.'],
    ];

    public const VIEW = 'resit_score.view';
    public const CREATE = 'resit_score.create';
    public const UPDATE = 'resit_score.update';
    public const DELETE = 'resit_score.delete';
}
