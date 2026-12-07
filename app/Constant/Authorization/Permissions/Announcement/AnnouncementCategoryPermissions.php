<?php

namespace App\Constant\Authorization\Permissions\Announcement;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class AnnouncementCategoryPermissions extends PermissionGroup
{
    protected const RESOURCE = 'announcement_category';
    protected const LABEL = 'Announcement Categories & Tags';
    protected const MODULE = PermissionModules::COMMUNICATION;
    protected const DESCRIPTION = 'The categories and tags announcements are organised with.';

    public const VIEW = 'announcement_category.view';
    public const CREATE = 'announcement_category.create';
    public const UPDATE = 'announcement_category.update';
    public const DELETE = 'announcement_category.delete';
}
