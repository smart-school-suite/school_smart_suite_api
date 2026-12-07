<?php

namespace App\Constant\Authorization\Permissions\TuitionFee;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class TuitionFeePermissions extends PermissionGroup
{
    protected const RESOURCE = 'tuition_fee';
    protected const LABEL = 'Tuition Fees';
    protected const MODULE = PermissionModules::FINANCE;
    protected const DESCRIPTION = 'Tuition fees owed and paid, debtors and tuition payment transactions.';
    protected const DETAILS = [
        self::PAY => ['Record payments', 'Record tuition fee payments.'],
        self::REVERSE => ['Reverse payments', 'Reverse tuition fee payment transactions.'],
        self::DELETE => ['Delete', 'Delete tuition fee records and payment transactions.'],
    ];

    public const VIEW = 'tuition_fee.view';
    public const PAY = 'tuition_fee.pay';
    public const REVERSE = 'tuition_fee.reverse';
    public const DELETE = 'tuition_fee.delete';
}
