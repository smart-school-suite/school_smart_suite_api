<?php

namespace App\Constant\Authorization\Permissions\Election;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class ElectionRolePermissions extends PermissionGroup
{
    protected const RESOURCE = 'election_role';
    protected const LABEL = 'Election Positions & Office Holders';
    protected const MODULE = PermissionModules::ELECTIONS;
    protected const DESCRIPTION = 'Election positions, election types, office terms and office holders.';

    public const VIEW = 'election_role.view';
    public const CREATE = 'election_role.create';
    public const UPDATE = 'election_role.update';
    public const DELETE = 'election_role.delete';
}
