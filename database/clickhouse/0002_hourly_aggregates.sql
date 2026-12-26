-- Hourly aggregates, filled by materialized views as raw rows arrive. Dashboards
-- over days and months read these instead of scanning every request.
--
-- latency maps a bucket of App\AnalyticsEngine\Live\LatencyHistogram to a count.
-- Unlike stored percentiles, the counts can be added over any period, and to
-- the ones Redis holds.

CREATE TABLE IF NOT EXISTS http_requests_hourly
(
    hour             DateTime('UTC'),
    tenant_id        LowCardinality(String),
    school_branch_id LowCardinality(String),
    application      LowCardinality(String),
    method           LowCardinality(String),
    route            LowCardinality(String),
    status           UInt16,
    requests         SimpleAggregateFunction(sum, UInt64),
    duration_us      SimpleAggregateFunction(sum, UInt64),
    max_duration_ms  SimpleAggregateFunction(max, Float32),
    request_bytes    SimpleAggregateFunction(sum, UInt64),
    response_bytes   SimpleAggregateFunction(sum, UInt64),
    latency          SimpleAggregateFunction(sumMap, Map(UInt8, UInt64)),
    users            AggregateFunction(uniq, String)
)
ENGINE = AggregatingMergeTree
PARTITION BY toYYYYMM(hour)
ORDER BY (tenant_id, school_branch_id, hour, route, method, status, application)
TTL hour + INTERVAL {retention.http_requests_hourly} DAY
SETTINGS non_replicated_deduplication_window = 10000, ttl_only_drop_parts = 1;

CREATE MATERIALIZED VIEW IF NOT EXISTS http_requests_hourly_mv TO http_requests_hourly AS
SELECT
    toStartOfHour(occurred_at) AS hour,
    tenant_id, school_branch_id, application, method, route, status,
    count() AS requests,
    sum(toUInt64(round(r.duration_ms * 1000))) AS duration_us,
    max(r.duration_ms) AS max_duration_ms,
    sum(r.request_bytes) AS request_bytes,
    sum(r.response_bytes) AS response_bytes,
    sumMap(map(latency_bucket, toUInt64(1))) AS latency,
    uniqStateIf(user_id, user_id != '') AS users
FROM http_requests AS r
GROUP BY hour, tenant_id, school_branch_id, application, method, route, status;

CREATE TABLE IF NOT EXISTS application_events_hourly
(
    hour             DateTime('UTC'),
    tenant_id        LowCardinality(String),
    school_branch_id LowCardinality(String),
    event_category   LowCardinality(String),
    event_name       LowCardinality(String),
    user_type        LowCardinality(String),
    events           SimpleAggregateFunction(sum, UInt64),
    users            AggregateFunction(uniq, String)
)
ENGINE = AggregatingMergeTree
PARTITION BY toYYYYMM(hour)
ORDER BY (tenant_id, school_branch_id, hour, event_category, event_name, user_type)
TTL hour + INTERVAL {retention.application_events_hourly} DAY
SETTINGS non_replicated_deduplication_window = 10000, ttl_only_drop_parts = 1;

CREATE MATERIALIZED VIEW IF NOT EXISTS application_events_hourly_mv TO application_events_hourly AS
SELECT
    toStartOfHour(occurred_at) AS hour,
    tenant_id, school_branch_id, event_category, event_name, user_type,
    count() AS events,
    uniqStateIf(user_id, user_id != '') AS users
FROM application_events
GROUP BY hour, tenant_id, school_branch_id, event_category, event_name, user_type;
