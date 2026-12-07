<?php

namespace App\Constant\Authorization\Permissions\SchoolEvent;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class SchoolEventCategoryPermissions extends PermissionGroup
{
    protected const RESOURCE = 'school_event_category';
    protected const LABEL = 'School Event Categories & Tags';
    protected const MODULE = PermissionModules::COMMUNICATION;
    protected const DESCRIPTION = 'The categories and tags school events are organised with.';

    public const VIEW = 'school_event_category.view';
    public const CREATE = 'school_event_category.create';
    public const UPDATE = 'school_event_category.update';
    public const DELETE = 'school_event_category.delete';
}
