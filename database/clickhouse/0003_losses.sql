-- What the engine could not keep (App\AnalyticsEngine\Reliability\LossLedger):
-- reports over such an hour are marked incomplete. events = 0 means "possibly
-- some, number unknown". Few rows, kept for good.
CREATE TABLE IF NOT EXISTS analytics_losses
(
    hour        DateTime('UTC'),
    dataset     LowCardinality(String),
    reason      LowCardinality(String),
    events      UInt64,
    recorded_at DateTime('UTC') DEFAULT now()
)
ENGINE = MergeTree
ORDER BY (hour, dataset, reason)
SETTINGS non_replicated_deduplication_window = 10000;
