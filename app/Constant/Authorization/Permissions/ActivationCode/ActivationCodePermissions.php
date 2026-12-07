<?php

namespace App\Constant\Authorization\Permissions\ActivationCode;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class ActivationCodePermissions extends PermissionGroup
{
    protected const RESOURCE = 'activation_code';
    protected const LABEL = 'Activation Codes';
    protected const MODULE = PermissionModules::FINANCE;
    protected const DESCRIPTION = 'Activation codes the school buys, and their use on student and teacher accounts.';
    protected const DETAILS = [
        self::PURCHASE => ['Purchase', 'Buy activation codes for the school.'],
        self::ASSIGN => ['Activate accounts', 'Use activation codes to activate student and teacher accounts.'],
    ];

    public const VIEW = 'activation_code.view';
    public const PURCHASE = 'activation_code.purchase';
    public const ASSIGN = 'activation_code.assign';
}
