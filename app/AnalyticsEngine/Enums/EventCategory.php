<?php

namespace App\AnalyticsEngine\Enums;

enum EventCategory: string
{
    // Business events (application_events).
    case Authentication = 'authentication';
    case People = 'people';
    case Academic = 'academic';
    case Timetable = 'timetable';
    case Election = 'election';
    case Communication = 'communication';
    case Finance = 'finance';
    case General = 'general';

    // Technical events, one dataset each.
    case Http = 'http';
    case Error = 'error';
    case Job = 'job';
    case Database = 'database';
    case Notification = 'notification';
    case Scheduler = 'scheduler';
    case System = 'system';

    /** The category of an event name, from its first segment (config analytics.events.categories). */
    public static function forName(string $eventName): self
    {
        $prefix = strstr($eventName, '.', true) ?: $eventName;

        return self::tryFrom((string) config("analytics.events.categories.{$prefix}")) ?? self::General;
    }
}
