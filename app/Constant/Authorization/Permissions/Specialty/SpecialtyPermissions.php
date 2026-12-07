<?php

namespace App\Constant\Authorization\Permissions\Specialty;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class SpecialtyPermissions extends PermissionGroup
{
    protected const RESOURCE = 'specialty';
    protected const LABEL = 'Specialties';
    protected const MODULE = PermissionModules::ACADEMICS;
    protected const DESCRIPTION = 'Specialties (programmes) offered by the school.';

    public const VIEW = 'specialty.view';
    public const CREATE = 'specialty.create';
    public const UPDATE = 'specialty.update';
    public const DELETE = 'specialty.delete';
}
