<?php

namespace App\Constant\Authorization\Permissions\AcademicYear;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class AcademicYearPermissions extends PermissionGroup
{
    protected const RESOURCE = 'academic_year';
    protected const LABEL = 'Academic Years';
    protected const MODULE = PermissionModules::ACADEMICS;
    protected const DESCRIPTION = 'The school\'s academic years.';

    public const VIEW = 'academic_year.view';
    public const CREATE = 'academic_year.create';
    public const UPDATE = 'academic_year.update';
    public const DELETE = 'academic_year.delete';
}
