-- Raw tables, one per dataset (App\AnalyticsEngine\Enums\Dataset).
--
-- Common choices, explained in docs/analytics.md ("ClickHouse"):
--   * '' instead of NULL for missing ids and labels; Nullable only for measurements
--     where "not measured" differs from 0.
--   * Monthly partitions, never by tenant: tenants would multiply the parts.
--   * event_id ends the sorting key but not the primary key, so the index stays
--     small and ReplacingMergeTree removes a record stored twice.
--   * non_replicated_deduplication_window makes ClickHouse ignore a repeated
--     insert_deduplication_token, i.e. a batch sent again after a lost answer.
--   * properties is JSON text (JSONExtract* reads it), so new properties need no change here.

-- One row per API request. route is the route template, never the URL.
CREATE TABLE IF NOT EXISTS http_requests
(
    event_id            UUID,
    event_name          LowCardinality(String),
    event_version       UInt16,
    occurred_at         DateTime64(3, 'UTC') CODEC(DoubleDelta, ZSTD(1)),
    received_at         DateTime64(3, 'UTC') CODEC(DoubleDelta, ZSTD(1)),
    tenant_id           LowCardinality(String),
    school_branch_id    LowCardinality(String),
    user_id             String CODEC(ZSTD(1)),
    user_type           LowCardinality(String),
    session_id          String CODEC(ZSTD(1)),
    source              LowCardinality(String),
    environment         LowCardinality(String),
    application         LowCardinality(String),
    application_version LowCardinality(String),
    trace_id            String CODEC(ZSTD(1)),
    method              LowCardinality(String),
    route               LowCardinality(String),
    status              UInt16,
    duration_ms         Float32,
    latency_bucket      UInt8,
    request_bytes       UInt64,
    response_bytes      UInt64,
    properties          String CODEC(ZSTD(3)),
    INDEX trace_id_index trace_id TYPE bloom_filter(0.01) GRANULARITY 4
)
ENGINE = ReplacingMergeTree(received_at)
PARTITION BY toYYYYMM(occurred_at)
PRIMARY KEY (tenant_id, school_branch_id, toStartOfHour(occurred_at), route)
ORDER BY (tenant_id, school_branch_id, toStartOfHour(occurred_at), route, event_id)
TTL toDateTime(occurred_at) + INTERVAL {retention.http_requests} DAY
SETTINGS non_replicated_deduplication_window = 10000, ttl_only_drop_parts = 1;

-- Business events (Analytics::track()).
CREATE TABLE IF NOT EXISTS application_events
(
    event_id            UUID,
    event_name          LowCardinality(String),
    event_version       UInt16,
    occurred_at         DateTime64(3, 'UTC') CODEC(DoubleDelta, ZSTD(1)),
    received_at         DateTime64(3, 'UTC') CODEC(DoubleDelta, ZSTD(1)),
    tenant_id           LowCardinality(String),
    school_branch_id    LowCardinality(String),
    user_id             String CODEC(ZSTD(1)),
    user_type           LowCardinality(String),
    session_id          String CODEC(ZSTD(1)),
    source              LowCardinality(String),
    environment         LowCardinality(String),
    application         LowCardinality(String),
    application_version LowCardinality(String),
    trace_id            String CODEC(ZSTD(1)),
    event_category      LowCardinality(String),
    properties          String CODEC(ZSTD(3)),
    INDEX trace_id_index trace_id TYPE bloom_filter(0.01) GRANULARITY 4
)
ENGINE = ReplacingMergeTree(received_at)
PARTITION BY toYYYYMM(occurred_at)
PRIMARY KEY (tenant_id, school_branch_id, event_name, toStartOfHour(occurred_at))
ORDER BY (tenant_id, school_branch_id, event_name, toStartOfHour(occurred_at), event_id)
TTL toDateTime(occurred_at) + INTERVAL {retention.application_events} DAY
SETTINGS non_replicated_deduplication_window = 10000, ttl_only_drop_parts = 1;

-- Reported exceptions. fingerprint groups those with the same class and place.
CREATE TABLE IF NOT EXISTS application_errors
(
    event_id            UUID,
    event_name          LowCardinality(String),
    event_version       UInt16,
    occurred_at         DateTime64(3, 'UTC') CODEC(DoubleDelta, ZSTD(1)),
    received_at         DateTime64(3, 'UTC') CODEC(DoubleDelta, ZSTD(1)),
    tenant_id           LowCardinality(String),
    school_branch_id    LowCardinality(String),
    user_id             String CODEC(ZSTD(1)),
    user_type           LowCardinality(String),
    session_id          String CODEC(ZSTD(1)),
    source              LowCardinality(String),
    environment         LowCardinality(String),
    application         LowCardinality(String),
    application_version LowCardinality(String),
    trace_id            String CODEC(ZSTD(1)),
    exception           LowCardinality(String),
    code                LowCardinality(String),
    fingerprint         String,
    location            String CODEC(ZSTD(1)),
    origin              LowCardinality(String),
    message             String CODEC(ZSTD(3)),
    properties          String CODEC(ZSTD(3)),
    INDEX trace_id_index trace_id TYPE bloom_filter(0.01) GRANULARITY 4
)
ENGINE = ReplacingMergeTree(received_at)
PARTITION BY toYYYYMM(occurred_at)
PRIMARY KEY (tenant_id, school_branch_id, toStartOfHour(occurred_at))
ORDER BY (tenant_id, school_branch_id, toStartOfHour(occurred_at), event_id)
TTL toDateTime(occurred_at) + INTERVAL {retention.application_errors} DAY
SETTINGS non_replicated_deduplication_window = 10000, ttl_only_drop_parts = 1;

-- Queue lifecycle: job.dispatched, started, completed, failed, retried.
CREATE TABLE IF NOT EXISTS background_jobs
(
    event_id            UUID,
    event_name          LowCardinality(String),
    event_version       UInt16,
    occurred_at         DateTime64(3, 'UTC') CODEC(DoubleDelta, ZSTD(1)),
    received_at         DateTime64(3, 'UTC') CODEC(DoubleDelta, ZSTD(1)),
    tenant_id           LowCardinality(String),
    school_branch_id    LowCardinality(String),
    user_id             String CODEC(ZSTD(1)),
    user_type           LowCardinality(String),
    session_id          String CODEC(ZSTD(1)),
    source              LowCardinality(String),
    environment         LowCardinality(String),
    application         LowCardinality(String),
    application_version LowCardinality(String),
    trace_id            String CODEC(ZSTD(1)),
    job                 LowCardinality(String),
    job_id              String CODEC(ZSTD(1)),
    queue               LowCardinality(String),
    connection          LowCardinality(String),
    attempt             UInt16,
    duration_ms         Nullable(Float64),
    wait_ms             Nullable(Float64),
    exception           LowCardinality(String),
    properties          String CODEC(ZSTD(3)),
    INDEX trace_id_index trace_id TYPE bloom_filter(0.01) GRANULARITY 4
)
ENGINE = ReplacingMergeTree(received_at)
PARTITION BY toYYYYMM(occurred_at)
PRIMARY KEY (tenant_id, school_branch_id, job, toStartOfHour(occurred_at))
ORDER BY (tenant_id, school_branch_id, job, toStartOfHour(occurred_at), event_id)
TTL toDateTime(occurred_at) + INTERVAL {retention.background_jobs} DAY
SETTINGS non_replicated_deduplication_window = 10000, ttl_only_drop_parts = 1;

-- database.summary (one per request or job), slow_query, error, deadlock, connection_failed.
CREATE TABLE IF NOT EXISTS database_metrics
(
    event_id            UUID,
    event_name          LowCardinality(String),
    event_version       UInt16,
    occurred_at         DateTime64(3, 'UTC') CODEC(DoubleDelta, ZSTD(1)),
    received_at         DateTime64(3, 'UTC') CODEC(DoubleDelta, ZSTD(1)),
    tenant_id           LowCardinality(String),
    school_branch_id    LowCardinality(String),
    user_id             String CODEC(ZSTD(1)),
    user_type           LowCardinality(String),
    session_id          String CODEC(ZSTD(1)),
    source              LowCardinality(String),
    environment         LowCardinality(String),
    application         LowCardinality(String),
    application_version LowCardinality(String),
    trace_id            String CODEC(ZSTD(1)),
    connection          LowCardinality(String),
    driver              LowCardinality(String),
    origin              LowCardinality(String),
    query_count         UInt32,
    slow_count          UInt32,
    duration_ms         Float64,
    max_ms              Float64,
    transaction_count   UInt32,
    transaction_ms      Float64,
    rollback_count      UInt32,
    fingerprint         String,
    statement           String CODEC(ZSTD(3)),
    error_code          LowCardinality(String),
    properties          String CODEC(ZSTD(3))
)
ENGINE = ReplacingMergeTree(received_at)
PARTITION BY toYYYYMM(occurred_at)
PRIMARY KEY (event_name, connection, toStartOfHour(occurred_at))
ORDER BY (event_name, connection, toStartOfHour(occurred_at), event_id)
TTL toDateTime(occurred_at) + INTERVAL {retention.database_metrics} DAY
SETTINGS non_replicated_deduplication_window = 10000, ttl_only_drop_parts = 1;

-- Notification lifecycle per channel. provider_accepted is not delivery.
CREATE TABLE IF NOT EXISTS notification_events
(
    event_id            UUID,
    event_name          LowCardinality(String),
    event_version       UInt16,
    occurred_at         DateTime64(3, 'UTC') CODEC(DoubleDelta, ZSTD(1)),
    received_at         DateTime64(3, 'UTC') CODEC(DoubleDelta, ZSTD(1)),
    tenant_id           LowCardinality(String),
    school_branch_id    LowCardinality(String),
    user_id             String CODEC(ZSTD(1)),
    user_type           LowCardinality(String),
    session_id          String CODEC(ZSTD(1)),
    source              LowCardinality(String),
    environment         LowCardinality(String),
    application         LowCardinality(String),
    application_version LowCardinality(String),
    trace_id            String CODEC(ZSTD(1)),
    channel             LowCardinality(String),
    notification        LowCardinality(String),
    notification_id     String CODEC(ZSTD(1)),
    provider            LowCardinality(String),
    error_code          LowCardinality(String),
    latency_ms          Nullable(Float64),
    properties          String CODEC(ZSTD(3))
)
ENGINE = ReplacingMergeTree(received_at)
PARTITION BY toYYYYMM(occurred_at)
PRIMARY KEY (tenant_id, school_branch_id, toStartOfHour(occurred_at))
ORDER BY (tenant_id, school_branch_id, toStartOfHour(occurred_at), event_id)
TTL toDateTime(occurred_at) + INTERVAL {retention.notification_events} DAY
SETTINGS non_replicated_deduplication_window = 10000, ttl_only_drop_parts = 1;

-- Timetable generation: scheduler.requested, completed, partial, infeasible, failed.
CREATE TABLE IF NOT EXISTS scheduler_events
(
    event_id            UUID,
    event_name          LowCardinality(String),
    event_version       UInt16,
    occurred_at         DateTime64(3, 'UTC') CODEC(DoubleDelta, ZSTD(1)),
    received_at         DateTime64(3, 'UTC') CODEC(DoubleDelta, ZSTD(1)),
    tenant_id           LowCardinality(String),
    school_branch_id    LowCardinality(String),
    user_id             String CODEC(ZSTD(1)),
    user_type           LowCardinality(String),
    session_id          String CODEC(ZSTD(1)),
    source              LowCardinality(String),
    environment         LowCardinality(String),
    application         LowCardinality(String),
    application_version LowCardinality(String),
    trace_id            String CODEC(ZSTD(1)),
    engine              LowCardinality(String),
    run_id              String,
    duration_ms         Nullable(Float64),
    courses             Nullable(UInt32),
    teachers            Nullable(UInt32),
    rooms               Nullable(UInt32),
    slots               Nullable(UInt32),
    unplaced            Nullable(UInt32),
    score               Nullable(Float64),
    hard_violations     Nullable(UInt32),
    soft_violations     Nullable(UInt32),
    properties          String CODEC(ZSTD(3))
)
ENGINE = ReplacingMergeTree(received_at)
PARTITION BY toYYYYMM(occurred_at)
PRIMARY KEY (tenant_id, school_branch_id, toStartOfHour(occurred_at))
ORDER BY (tenant_id, school_branch_id, toStartOfHour(occurred_at), event_id)
TTL toDateTime(occurred_at) + INTERVAL {retention.scheduler_events} DAY
SETTINGS non_replicated_deduplication_window = 10000, ttl_only_drop_parts = 1;

-- Gauges, counters and timings (Analytics::gauge(), increment(), timing()).
CREATE TABLE IF NOT EXISTS system_metrics
(
    event_id            UUID,
    event_name          LowCardinality(String),
    event_version       UInt16,
    occurred_at         DateTime64(3, 'UTC') CODEC(DoubleDelta, ZSTD(1)),
    received_at         DateTime64(3, 'UTC') CODEC(DoubleDelta, ZSTD(1)),
    tenant_id           LowCardinality(String),
    school_branch_id    LowCardinality(String),
    user_id             String CODEC(ZSTD(1)),
    user_type           LowCardinality(String),
    session_id          String CODEC(ZSTD(1)),
    source              LowCardinality(String),
    environment         LowCardinality(String),
    application         LowCardinality(String),
    application_version LowCardinality(String),
    trace_id            String CODEC(ZSTD(1)),
    kind                LowCardinality(String),
    value               Float64,
    unit                LowCardinality(String),
    labels              Map(LowCardinality(String), String),
    properties          String CODEC(ZSTD(3))
)
ENGINE = ReplacingMergeTree(received_at)
PARTITION BY toYYYYMM(occurred_at)
PRIMARY KEY (event_name, toStartOfHour(occurred_at))
ORDER BY (event_name, toStartOfHour(occurred_at), event_id)
TTL toDateTime(occurred_at) + INTERVAL {retention.system_metrics} DAY
SETTINGS non_replicated_deduplication_window = 10000, ttl_only_drop_parts = 1;
