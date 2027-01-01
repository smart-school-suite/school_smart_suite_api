<?php

namespace App\AnalyticsEngine\Enums;

/** Every question the read engine answers. There is no free-form query. */
enum Report: string
{
    case Overview = 'overview';
    case Realtime = 'realtime';
    case Requests = 'requests';
    case Endpoints = 'endpoints';
    case Users = 'users';
    case Features = 'features';
    case Errors = 'errors';
    case Jobs = 'jobs';
    case Notifications = 'notifications';
    case Scheduler = 'scheduler';
    case Branches = 'branches';
    case Tenants = 'tenants';
    case Database = 'database';
    case System = 'system';

    /** Levels allowed to see the report. Infrastructure and comparisons stay above the branch. */
    public function availableAt(string $level): bool
    {
        return match ($this) {
            self::Tenants, self::Database, self::System => $level === 'platform',
            self::Branches => $level === 'tenant',
            default => true,
        };
    }
}
