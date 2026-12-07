<?php

namespace App\Constant\Authorization\Permissions\Announcement;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class AnnouncementPermissions extends PermissionGroup
{
    protected const RESOURCE = 'announcement';
    protected const LABEL = 'Announcements';
    protected const MODULE = PermissionModules::COMMUNICATION;
    protected const DESCRIPTION = 'Announcements, their audiences and engagement statistics.';

    public const VIEW = 'announcement.view';
    public const CREATE = 'announcement.create';
    public const UPDATE = 'announcement.update';
    public const DELETE = 'announcement.delete';
}
