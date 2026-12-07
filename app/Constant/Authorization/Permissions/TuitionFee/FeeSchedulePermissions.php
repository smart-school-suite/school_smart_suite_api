<?php

namespace App\Constant\Authorization\Permissions\TuitionFee;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class FeeSchedulePermissions extends PermissionGroup
{
    protected const RESOURCE = 'fee_schedule';
    protected const LABEL = 'Fee Schedules';
    protected const MODULE = PermissionModules::FINANCE;
    protected const DESCRIPTION = 'Tuition fee payment schedules and their instalment slots.';

    public const VIEW = 'fee_schedule.view';
    public const CREATE = 'fee_schedule.create';
    public const UPDATE = 'fee_schedule.update';
    public const DELETE = 'fee_schedule.delete';
}
