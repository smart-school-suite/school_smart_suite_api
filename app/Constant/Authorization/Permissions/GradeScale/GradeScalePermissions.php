<?php

namespace App\Constant\Authorization\Permissions\GradeScale;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class GradeScalePermissions extends PermissionGroup
{
    protected const RESOURCE = 'grade_scale';
    protected const LABEL = 'Grade Scales';
    protected const MODULE = PermissionModules::ACADEMICS;
    protected const DESCRIPTION = 'Grade scales and the grading configuration of exams.';

    public const VIEW = 'grade_scale.view';
    public const CREATE = 'grade_scale.create';
    public const UPDATE = 'grade_scale.update';
    public const DELETE = 'grade_scale.delete';
}
