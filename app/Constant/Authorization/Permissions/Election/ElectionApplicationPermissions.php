<?php

namespace App\Constant\Authorization\Permissions\Election;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class ElectionApplicationPermissions extends PermissionGroup
{
    protected const RESOURCE = 'election_application';
    protected const LABEL = 'Election Applications & Candidates';
    protected const MODULE = PermissionModules::ELECTIONS;
    protected const DESCRIPTION = 'Candidacy applications and election candidates.';
    protected const DETAILS = [
        self::REVIEW => ['Review', 'Approve or reject applications, and disqualify or reinstate candidates.'],
        self::UPDATE => ['Update', 'Edit applications on a student\'s behalf.'],
    ];

    public const VIEW = 'election_application.view';
    public const REVIEW = 'election_application.review';
    public const UPDATE = 'election_application.update';
    public const DELETE = 'election_application.delete';
}
