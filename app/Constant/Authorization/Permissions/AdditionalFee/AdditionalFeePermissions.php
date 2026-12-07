<?php

namespace App\Constant\Authorization\Permissions\AdditionalFee;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class AdditionalFeePermissions extends PermissionGroup
{
    protected const RESOURCE = 'additional_fee';
    protected const LABEL = 'Additional Fees';
    protected const MODULE = PermissionModules::FINANCE;
    protected const DESCRIPTION = 'Additional fees billed to students, and their payment transactions.';
    protected const DETAILS = [
        self::CREATE => ['Bill', 'Bill additional fees to students.'],
        self::DELETE => ['Delete', 'Delete additional fees and payment transactions.'],
        self::PAY => ['Record payments', 'Record additional fee payments.'],
        self::REVERSE => ['Reverse payments', 'Reverse additional fee payment transactions.'],
    ];

    public const VIEW = 'additional_fee.view';
    public const CREATE = 'additional_fee.create';
    public const UPDATE = 'additional_fee.update';
    public const DELETE = 'additional_fee.delete';
    public const PAY = 'additional_fee.pay';
    public const REVERSE = 'additional_fee.reverse';
}
