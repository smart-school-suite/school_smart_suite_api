<?php

namespace App\Constant\Authorization\Permissions\Subscription;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class SubscriptionPermissions extends PermissionGroup
{
    protected const RESOURCE = 'subscription';
    protected const LABEL = 'Subscription';
    protected const MODULE = PermissionModules::FINANCE;
    protected const DESCRIPTION = 'The school\'s subscription plan and subscription payments.';
    protected const DETAILS = [
        self::MANAGE => ['Manage', 'Upgrade or renew the subscription and manage subscription payment records.'],
    ];

    public const VIEW = 'subscription.view';
    public const MANAGE = 'subscription.manage';
}
