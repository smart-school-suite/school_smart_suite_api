<?php

/*
 * The analytics engine (app/AnalyticsEngine). See docs/analytics.md for how it
 * works and docs/analytics-operations.md for what each variable means.
 *
 * Off by default: with ANALYTICS_ENABLED=false no middleware, listener or
 * scheduled command is registered, and nothing connects to Redis or ClickHouse.
 */

$list = static fn (?string $value): array => array_values(array_filter(array_map('trim', explode(',', (string) $value)), 'strlen'));

return [

    'enabled' => (bool) env('ANALYTICS_ENABLED', false),

    // redis: buffer in Redis Streams. memory: this process only (tests). null: accept and discard.
    // env() turns the word "null" into null.
    'driver' => env('ANALYTICS_DRIVER', 'redis') ?? 'null',

    'redis' => [
        // A connection in config/database.php ("redis.analytics" reuses REDIS_HOST and friends).
        'connection' => env('ANALYTICS_REDIS_CONNECTION', 'analytics'),
        'namespace' => 'analytics',
        // After a Redis failure this server stops trying for this long, so an
        // outage costs one short timeout and not one per request.
        'circuit_seconds' => (int) env('ANALYTICS_REDIS_CIRCUIT_SECONDS', 15),
        // The memory Redis may use, where its own "maxmemory" is not set (MB, 0: unknown).
        'memory_limit_mb' => (int) env('ANALYTICS_REDIS_MEMORY_LIMIT_MB', 0),
        // Shares of that memory above which sheddable events are no longer stored,
        // and above which live counting stops too.
        'shed_at' => (float) env('ANALYTICS_REDIS_SHED_AT', 0.8),
        'stop_live_at' => (float) env('ANALYTICS_REDIS_STOP_LIVE_AT', 0.9),
    ],

    'clickhouse' => [
        'connection' => env('ANALYTICS_CLICKHOUSE_CONNECTION', 'clickhouse'),
        'insert_max_seconds' => (int) env('ANALYTICS_CLICKHOUSE_INSERT_MAX_SECONDS', 25),
        'query_max_seconds' => (int) env('ANALYTICS_CLICKHOUSE_QUERY_MAX_SECONDS', 8),
        'query_max_rows' => 10000,
        'query_max_memory_bytes' => (int) env('ANALYTICS_CLICKHOUSE_QUERY_MAX_MEMORY', 1024 ** 3),
    ],

    /*
     * The table analytics_outbox keeps events that must not be lost until
     * ClickHouse has them (Analytics::critical()).
     */
    'outbox' => [
        'enabled' => (bool) env('ANALYTICS_OUTBOX_ENABLED', true),
        'batch' => (int) env('ANALYTICS_OUTBOX_BATCH', 500),
        // Seconds after sending an event to the buffer until ClickHouse is asked for
        // it. Should exceed buffer.flush_interval. Doubles with every further look.
        'confirm_after' => max(1, (int) env('ANALYTICS_OUTBOX_CONFIRM_AFTER', 30)),
        // Also keep other events (not requests and metrics) there while Redis is away,
        // up to this many rows.
        'rescue' => (bool) env('ANALYTICS_OUTBOX_RESCUE', true),
        'rescue_max_rows' => (int) env('ANALYTICS_OUTBOX_RESCUE_MAX_ROWS', 100000),
    ],

    // Queue for critical events when the outbox table cannot be written.
    'queue' => [
        'connection' => env('ANALYTICS_QUEUE_CONNECTION'),
        'name' => env('ANALYTICS_QUEUE', 'default'),
    ],

    /*
     * Batches. A dataset is flushed when batch_size records wait, or when the
     * oldest has waited flush_interval seconds.
     *
     * max_length bounds each buffer. Above shed_at (a share of max_length)
     * datasets marked sheddable stop being stored, so business events, jobs and
     * errors keep the remaining room while ClickHouse is away.
     */
    'buffer' => [
        'flush_interval' => (float) env('ANALYTICS_FLUSH_INTERVAL', 5),
        'max_length' => (int) env('ANALYTICS_BUFFER_MAX_LENGTH', 200000),
        'shed_at' => (float) env('ANALYTICS_BUFFER_SHED_AT', 0.8),
        'dead_letter_max_length' => (int) env('ANALYTICS_DEAD_LETTER_MAX_LENGTH', 50000),
        'datasets' => [
            'http_requests' => ['batch_size' => (int) env('ANALYTICS_BATCH_HTTP_REQUESTS', 5000), 'sheddable' => true],
            'application_events' => ['batch_size' => (int) env('ANALYTICS_BATCH_APPLICATION_EVENTS', 2000)],
            'application_errors' => ['batch_size' => (int) env('ANALYTICS_BATCH_APPLICATION_ERRORS', 1000)],
            'background_jobs' => ['batch_size' => (int) env('ANALYTICS_BATCH_BACKGROUND_JOBS', 2000)],
            'database_metrics' => ['batch_size' => (int) env('ANALYTICS_BATCH_DATABASE_METRICS', 5000), 'sheddable' => true],
            'notification_events' => ['batch_size' => (int) env('ANALYTICS_BATCH_NOTIFICATION_EVENTS', 2000)],
            'scheduler_events' => ['batch_size' => (int) env('ANALYTICS_BATCH_SCHEDULER_EVENTS', 500)],
            'system_metrics' => ['batch_size' => (int) env('ANALYTICS_BATCH_SYSTEM_METRICS', 5000), 'sheddable' => true],
        ],
    ],

    'retry' => [
        // Rejections and worker crashes before a batch is moved to the dead letters.
        // ClickHouse being unreachable never counts: the batch waits instead.
        'max_attempts' => (int) env('ANALYTICS_RETRY_MAX_ATTEMPTS', 5),
        'base_seconds' => (float) env('ANALYTICS_RETRY_BASE_SECONDS', 2),
        'max_seconds' => (float) env('ANALYTICS_RETRY_MAX_SECONDS', 300),
        // The longest a worker rests between two tries while ClickHouse is away.
        'worker_max_seconds' => (float) env('ANALYTICS_RETRY_WORKER_MAX_SECONDS', 30),
        // A claimed batch another worker may take over. Must exceed CLICKHOUSE_TIMEOUT.
        'lease_seconds' => (int) env('ANALYTICS_LEASE_SECONDS', 120),
    ],

    // How long an event id is remembered. Only events that can arrive twice are
    // remembered: critical ones, ingested ones and those with a caller-given id.
    'dedupe_ttl' => (int) env('ANALYTICS_DEDUPE_TTL', 86400),

    'collector' => [
        // Events one request or job may hold before the rest are dropped.
        'max_events' => (int) env('ANALYTICS_COLLECTOR_MAX_EVENTS', 1000),
        // Events sent to Redis in one atomic script.
        'chunk' => 100,
    ],

    'events' => [
        'max_properties' => 50,
        'max_depth' => 3,
        'max_string' => 500,
        'max_bytes' => 8192,
        // Events older than this, or further in the future than the skew, are refused.
        'max_age_seconds' => 7 * 86400,
        'max_future_seconds' => 300,

        // First segment of the event name => category. Others are "general".
        'categories' => [
            'authentication' => 'authentication',
            'student' => 'people', 'teacher' => 'people', 'parent' => 'people', 'school_admin' => 'people', 'rbac' => 'people',
            'academic_year' => 'academic', 'semester' => 'academic', 'attendance' => 'academic', 'course' => 'academic',
            'examination' => 'academic', 'result' => 'academic', 'resit' => 'academic', 'resit_result' => 'academic', 'graduation' => 'academic', 'promotion' => 'academic',
            'timetable' => 'timetable', 'exam_timetable' => 'timetable', 'resit_timetable' => 'timetable', 'semester_timetable' => 'timetable',
            'election' => 'election',
            'announcement' => 'communication', 'school_event' => 'communication',
            'finance' => 'finance', 'tuition_fee' => 'finance', 'registration_fee' => 'finance', 'additional_fee' => 'finance',
            'job' => 'job', 'database' => 'database', 'notification' => 'notification', 'scheduler' => 'scheduler',
            'http' => 'http', 'error' => 'error',
        ],
    ],

    /*
     * Live read model. Seconds a bucket is kept after its last write, per bucket
     * size. "scopes" limits the finest buckets to the scopes that need them.
     */
    'live' => [
        'enabled' => (bool) env('ANALYTICS_LIVE_ENABLED', true),
        'buckets' => [
            'second' => ['ttl' => 180, 'scopes' => ['platform', 'tenant']],
            'minute' => ['ttl' => (int) env('ANALYTICS_LIVE_MINUTE_TTL', 3 * 3600)],
            'five_minute' => ['ttl' => (int) env('ANALYTICS_LIVE_FIVE_MINUTE_TTL', 25 * 3600)],
            'hour' => ['ttl' => (int) env('ANALYTICS_LIVE_HOUR_TTL', 3 * 86400)],
            'day' => ['ttl' => (int) env('ANALYTICS_LIVE_DAY_TTL', 15 * 86400)],
        ],
        // Hourly breakdowns (endpoints, features, jobs...).
        'breakdown_ttl' => (int) env('ANALYTICS_LIVE_BREAKDOWN_TTL', 26 * 3600),
        // Distinct values one breakdown hash holds; the rest are counted as "__other__".
        'breakdown_max_members' => (int) env('ANALYTICS_LIVE_BREAKDOWN_MAX', 1000),
        'max_gauges' => 500,
    ],

    'active_users' => [
        // Minutes of inactivity after which a user no longer counts as active.
        'windows' => array_map('intval', $list(env('ANALYTICS_ACTIVE_USER_WINDOWS', '5,15,60'))),
        'default_window' => (int) env('ANALYTICS_ACTIVE_USER_WINDOW', 15),
    ],

    // Days ClickHouse keeps each table; applied by analytics:clickhouse-install.
    'retention_days' => [
        'http_requests' => (int) env('ANALYTICS_RETENTION_HTTP_REQUESTS', 90),
        'application_events' => (int) env('ANALYTICS_RETENTION_APPLICATION_EVENTS', 730),
        'application_errors' => (int) env('ANALYTICS_RETENTION_APPLICATION_ERRORS', 180),
        'background_jobs' => (int) env('ANALYTICS_RETENTION_BACKGROUND_JOBS', 180),
        'database_metrics' => (int) env('ANALYTICS_RETENTION_DATABASE_METRICS', 30),
        'notification_events' => (int) env('ANALYTICS_RETENTION_NOTIFICATION_EVENTS', 365),
        'scheduler_events' => (int) env('ANALYTICS_RETENTION_SCHEDULER_EVENTS', 730),
        'system_metrics' => (int) env('ANALYTICS_RETENTION_SYSTEM_METRICS', 30),
        'http_requests_hourly' => (int) env('ANALYTICS_RETENTION_HTTP_REQUESTS_HOURLY', 730),
        'application_events_hourly' => (int) env('ANALYTICS_RETENTION_APPLICATION_EVENTS_HOURLY', 1825),
    ],

    'http' => [
        'enabled' => (bool) env('ANALYTICS_HTTP_ENABLED', true),
        'ignore_routes' => ['up', 'api/v1/analytics/ingest'],
        // Values the X-SSS-Application header may take; anything else is "unknown".
        'applications' => ['desktop', 'student-mobile', 'teacher-mobile', 'web'],
        'application_header' => 'X-SSS-Application',
        'version_header' => 'X-SSS-Version',
    ],

    'jobs' => [
        'enabled' => (bool) env('ANALYTICS_JOBS_ENABLED', true),
        'ignore' => [],
        // Queues whose backlog analytics:sample measures ("connection:queue" or "queue").
        'monitored_queues' => $list(env('ANALYTICS_MONITORED_QUEUES', 'push,default')),
    ],

    'database' => [
        'enabled' => (bool) env('ANALYTICS_DATABASE_ENABLED', true),
        'slow_query_ms' => (float) env('ANALYTICS_SLOW_QUERY_MS', 500),
        // Slow queries recorded one by one per request or job; all are counted.
        'max_slow_queries' => (int) env('ANALYTICS_MAX_SLOW_QUERIES', 5),
        // Keep the normalised statement (never its values) next to the fingerprint.
        'capture_statement' => (bool) env('ANALYTICS_CAPTURE_STATEMENTS', true),
    ],

    'errors' => [
        'enabled' => (bool) env('ANALYTICS_ERRORS_ENABLED', true),
        // Messages can quote personal data; Sentry has them. When on, they are redacted and shortened.
        'capture_message' => (bool) env('ANALYTICS_CAPTURE_ERROR_MESSAGES', false),
    ],

    'notifications' => ['enabled' => (bool) env('ANALYTICS_NOTIFICATIONS_ENABLED', true)],
    'business_events' => ['enabled' => (bool) env('ANALYTICS_BUSINESS_EVENTS_ENABLED', true)],
    'system' => ['enabled' => (bool) env('ANALYTICS_SYSTEM_METRICS_ENABLED', true)],

    /*
     * Services that may POST to /api/v1/analytics/ingest. A source without a
     * secret is refused. "events" lists the name prefixes it may send.
     */
    'ingest' => [
        'max_events' => 500,
        'max_bytes' => 1024 * 1024,
        'signature_tolerance' => 300,
        'rate_per_minute' => (int) env('ANALYTICS_INGEST_RATE_PER_MINUTE', 120),
        'sources' => [
            'timetable-scheduler' => [
                'secret' => env('ANALYTICS_INGEST_SCHEDULER_SECRET'),
                'events' => ['scheduler.'],
            ],
        ],
    ],

    'access' => [
        // Ids of app admins who may read platform-wide analytics. Empty: nobody.
        // Being an app admin is not enough.
        'platform_admin_ids' => $list(env('ANALYTICS_PLATFORM_ADMIN_IDS')),
        // Ids of school admins who may read all branches of their own university.
        // Not a permission: permissions are managed per branch, and this reaches beyond one.
        'tenant_admin_ids' => $list(env('ANALYTICS_TENANT_ADMIN_IDS')),
    ],

    'query' => [
        'max_range_days' => 400,
        'max_points' => 1500,
        'max_limit' => 100,
        'rate_per_minute' => (int) env('ANALYTICS_QUERY_RATE_PER_MINUTE', 120),
        // Waiting events one report adds up; with more it says they are not included.
        'max_pending' => (int) env('ANALYTICS_QUERY_MAX_PENDING', 20000),
        // Seconds a report is cached, by whether it includes the present.
        'cache_live_ttl' => (int) env('ANALYTICS_CACHE_LIVE_TTL', 5),
        'cache_historical_ttl' => (int) env('ANALYTICS_CACHE_HISTORICAL_TTL', 300),
    ],

    // Dashboard updates through the application's broadcaster (Ably).
    'publishing' => [
        'enabled' => (bool) env('ANALYTICS_PUBLISHING_ENABLED', false),
        'interval_seconds' => max(1, (int) env('ANALYTICS_PUBLISH_INTERVAL', 10)),
        // signal: "these parts changed", and dashboards fetch them. snapshot: the numbers themselves.
        'payload' => env('ANALYTICS_PUBLISH_PAYLOAD', 'signal'),
        'scopes' => $list(env('ANALYTICS_PUBLISH_SCOPES', 'platform,tenant,branch')),
        'max_scopes_per_cycle' => (int) env('ANALYTICS_PUBLISH_MAX_SCOPES', 200),
    ],

    // Limits of analytics:health and GET /api/v1/analytics/health: [warning, critical].
    'health' => [
        'alerts' => (bool) env('ANALYTICS_HEALTH_ALERTS', true),
        'memory_percent' => [70, 85],
        'buffer_percent' => [40, 80],
        'delay_seconds' => [(int) env('ANALYTICS_HEALTH_DELAY_WARNING', 120), (int) env('ANALYTICS_HEALTH_DELAY_CRITICAL', 900)],
        'dead_letters' => [1, 1000],
        'outbox_seconds' => [900, 7200],
        'lost_events' => [1, 10000],
    ],
];
