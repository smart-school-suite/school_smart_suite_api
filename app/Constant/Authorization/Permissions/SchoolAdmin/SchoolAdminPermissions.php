<?php

namespace App\Constant\Authorization\Permissions\SchoolAdmin;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class SchoolAdminPermissions extends PermissionGroup
{
    protected const RESOURCE = 'school_admin';
    protected const LABEL = 'School Administrators';
    protected const MODULE = PermissionModules::PEOPLE;
    protected const DESCRIPTION = 'Administrator accounts of this school branch. Roles and permissions are managed separately, under Administrator Access.';

    public const VIEW = 'school_admin.view';
    public const CREATE = 'school_admin.create';
    public const UPDATE = 'school_admin.update';
    public const DELETE = 'school_admin.delete';
}
