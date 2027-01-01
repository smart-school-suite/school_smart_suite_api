<?php

use App\AnalyticsEngine\Query\AnalyticsAuthorizer;
use App\AnalyticsEngine\Query\AnalyticsScope;
use Illuminate\Support\Facades\Broadcast;

// Aggregated live analytics. The same rule as the reports: AnalyticsAuthorizer.
Broadcast::channel('analytics.platform', function ($user) {
    return app(AnalyticsAuthorizer::class)->allows($user, AnalyticsScope::platform());
}, ['guards' => ['appAdmin']]);

Broadcast::channel('analytics.tenant.{schoolId}', function ($user, $schoolId) {
    return app(AnalyticsAuthorizer::class)->allows($user, AnalyticsScope::tenant($schoolId));
}, ['guards' => ['schooladmin', 'appAdmin']]);

Broadcast::channel('analytics.branch.{schoolBranchId}', function ($user, $schoolBranchId) {
    return app(AnalyticsAuthorizer::class)->allows($user, AnalyticsScope::branch($schoolBranchId));
}, ['guards' => ['schooladmin', 'appAdmin']]);
