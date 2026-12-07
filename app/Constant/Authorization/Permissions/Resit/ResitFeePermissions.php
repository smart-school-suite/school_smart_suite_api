<?php

namespace App\Constant\Authorization\Permissions\Resit;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class ResitFeePermissions extends PermissionGroup
{
    protected const RESOURCE = 'resit_fee';
    protected const LABEL = 'Resit Fees';
    protected const MODULE = PermissionModules::FINANCE;
    protected const DESCRIPTION = 'Resit fee payments and their transactions.';
    protected const DETAILS = [
        self::PAY => ['Record payments', 'Record resit fee payments.'],
        self::REVERSE => ['Reverse payments', 'Reverse resit fee payment transactions.'],
        self::DELETE => ['Delete', 'Delete resit fee payment transactions.'],
    ];

    public const VIEW = 'resit_fee.view';
    public const PAY = 'resit_fee.pay';
    public const REVERSE = 'resit_fee.reverse';
    public const DELETE = 'resit_fee.delete';
}
