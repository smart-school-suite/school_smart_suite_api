<?php

namespace App\Constant\Authorization\Permissions\Resit;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class ResitPermissions extends PermissionGroup
{
    protected const RESOURCE = 'resit';
    protected const LABEL = 'Resits';
    protected const MODULE = PermissionModules::EXAMS;
    protected const DESCRIPTION = 'Resit exams, resit candidates and the resits students carry.';

    public const VIEW = 'resit.view';
    public const UPDATE = 'resit.update';
    public const DELETE = 'resit.delete';
}
