<?php

namespace App\Constant\Authorization\Permissions\RegistrationFee;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class RegistrationFeePermissions extends PermissionGroup
{
    protected const RESOURCE = 'registration_fee';
    protected const LABEL = 'Registration Fees';
    protected const MODULE = PermissionModules::FINANCE;
    protected const DESCRIPTION = 'Registration fees and their payment transactions.';
    protected const DETAILS = [
        self::PAY => ['Record payments', 'Record registration fee payments.'],
        self::REVERSE => ['Reverse payments', 'Reverse registration fee payment transactions.'],
        self::DELETE => ['Delete', 'Delete registration fee records and payment transactions.'],
    ];

    public const VIEW = 'registration_fee.view';
    public const PAY = 'registration_fee.pay';
    public const REVERSE = 'registration_fee.reverse';
    public const DELETE = 'registration_fee.delete';
}
