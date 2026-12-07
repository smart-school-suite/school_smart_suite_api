<?php

namespace App\Constant\Authorization\Permissions\TuitionFee;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class FeeWaiverPermissions extends PermissionGroup
{
    protected const RESOURCE = 'fee_waiver';
    protected const LABEL = 'Fee Waivers';
    protected const MODULE = PermissionModules::FINANCE;
    protected const DESCRIPTION = 'Tuition fee waivers granted to students.';

    public const VIEW = 'fee_waiver.view';
    public const CREATE = 'fee_waiver.create';
    public const UPDATE = 'fee_waiver.update';
    public const DELETE = 'fee_waiver.delete';
}
