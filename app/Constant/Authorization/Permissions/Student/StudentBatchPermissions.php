<?php

namespace App\Constant\Authorization\Permissions\Student;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class StudentBatchPermissions extends PermissionGroup
{
    protected const RESOURCE = 'student_batch';
    protected const LABEL = 'Student Batches';
    protected const MODULE = PermissionModules::PEOPLE;
    protected const DESCRIPTION = 'Student batches (cohorts) and their graduation dates.';

    public const VIEW = 'student_batch.view';
    public const CREATE = 'student_batch.create';
    public const UPDATE = 'student_batch.update';
    public const DELETE = 'student_batch.delete';
}
