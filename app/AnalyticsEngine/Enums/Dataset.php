<?php

namespace App\AnalyticsEngine\Enums;

/** Each dataset has its own buffer in Redis and its own table in ClickHouse. */
enum Dataset: string
{
    case HttpRequests = 'http_requests';
    case ApplicationEvents = 'application_events';
    case ApplicationErrors = 'application_errors';
    case BackgroundJobs = 'background_jobs';
    case DatabaseMetrics = 'database_metrics';
    case NotificationEvents = 'notification_events';
    case SchedulerEvents = 'scheduler_events';
    case SystemMetrics = 'system_metrics';

    public static function forCategory(EventCategory $category): self
    {
        return match ($category) {
            EventCategory::Http => self::HttpRequests,
            EventCategory::Error => self::ApplicationErrors,
            EventCategory::Job => self::BackgroundJobs,
            EventCategory::Database => self::DatabaseMetrics,
            EventCategory::Notification => self::NotificationEvents,
            EventCategory::Scheduler => self::SchedulerEvents,
            EventCategory::System => self::SystemMetrics,
            default => self::ApplicationEvents,
        };
    }

    public function batchSize(): int
    {
        return max(1, (int) config("analytics.buffer.datasets.{$this->value}.batch_size", 1000));
    }

    /** Whether records may be left out of storage when the buffer is nearly full. */
    public function sheddable(): bool
    {
        return (bool) config("analytics.buffer.datasets.{$this->value}.sheddable", false);
    }
}
