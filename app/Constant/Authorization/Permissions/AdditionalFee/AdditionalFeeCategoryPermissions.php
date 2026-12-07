<?php

namespace App\Constant\Authorization\Permissions\AdditionalFee;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class AdditionalFeeCategoryPermissions extends PermissionGroup
{
    protected const RESOURCE = 'additional_fee_category';
    protected const LABEL = 'Additional Fee Categories';
    protected const MODULE = PermissionModules::FINANCE;
    protected const DESCRIPTION = 'Categories additional fees are grouped under.';

    public const VIEW = 'additional_fee_category.view';
    public const CREATE = 'additional_fee_category.create';
    public const UPDATE = 'additional_fee_category.update';
    public const DELETE = 'additional_fee_category.delete';
}
