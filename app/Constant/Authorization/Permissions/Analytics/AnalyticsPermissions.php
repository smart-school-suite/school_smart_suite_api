<?php

namespace App\Constant\Authorization\Permissions\Analytics;

use App\Constant\Authorization\Permissions\PermissionGroup;
use App\Constant\Authorization\Permissions\PermissionModules;

final class AnalyticsPermissions extends PermissionGroup
{
    protected const RESOURCE = 'analytics';
    protected const LABEL = 'Analytics';
    protected const MODULE = PermissionModules::ANALYTICS;
    protected const DESCRIPTION = 'School dashboards and statistics.';
    protected const DETAILS = [
        self::ACADEMIC => ['Academic analytics', 'See academic statistics: pass and fail rates, GPA, grade distribution and resits.'],
        self::FINANCIAL => ['Financial analytics', 'See financial statistics: revenue, fee payment rates and expenses.'],
        self::OPERATIONAL => ['Operational analytics', 'See operational statistics: enrolment, dropout, retention and staffing ratios.'],
    ];

    public const ACADEMIC = 'analytics.academic';
    public const FINANCIAL = 'analytics.financial';
    public const OPERATIONAL = 'analytics.operational';
}
