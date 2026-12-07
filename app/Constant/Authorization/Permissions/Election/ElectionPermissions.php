<?php

namespace App\Constant\Authorization\Permissions\Election;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class ElectionPermissions extends PermissionGroup
{
    protected const RESOURCE = 'election';
    protected const LABEL = 'Elections';
    protected const MODULE = PermissionModules::ELECTIONS;
    protected const DESCRIPTION = 'Elections, their participants, voting and results.';
    protected const DETAILS = [
        self::UPDATE => ['Update', 'Edit, publish, cancel and close elections, configure participants and publish results.'],
    ];

    public const VIEW = 'election.view';
    public const CREATE = 'election.create';
    public const UPDATE = 'election.update';
    public const DELETE = 'election.delete';
}
