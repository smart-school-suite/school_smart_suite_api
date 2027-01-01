<?php

namespace App\AnalyticsEngine\Storage;

use App\AnalyticsEngine\Contracts\AnalyticsStore;
use App\AnalyticsEngine\Enums\Dataset;
use ClickHouse\Laravel\Connection;
use Illuminate\Support\Str;
use JsonException;

/**
 * Inserts one batch per request, streamed as JSONEachRow through the package's
 * insertUsingFormat(), so no value is ever escaped into SQL.
 */
class ClickHouseStore implements AnalyticsStore
{
    public function __construct(private readonly ClickHouseConnection $clickhouse) {}

    public function insert(Dataset $dataset, array $rows, string $token): void
    {
        if ($rows === []) {
            return;
        }
        try {
            // Not the package's JsonEachRowEncoder: it refuses objects, which Map columns need.
            $data = implode("\n", array_map(static fn ($row) => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION), $rows));
        } catch (JsonException $e) {
            throw new StoreRejected('The batch cannot be encoded: ' . $e->getMessage(), 0, $e);
        }

        $columns = implode(', ', array_keys(reset($rows)));
        $settings = implode(', ', [
            // The same token again is a repeat of this batch: ClickHouse skips it, in the
            // hourly views as well.
            "insert_deduplication_token = '" . preg_replace('/[^\w\-]/', '', $token) . "'",
            'deduplicate_blocks_in_dependent_materialized_views = 1',
            'async_insert = 0',
            // One block per partition, or the token would not cover the whole batch.
            'max_insert_block_size = 1000000',
            'input_format_parallel_parsing = 0',
            'date_time_input_format = \'basic\'',
            'max_execution_time = ' . (int) config('analytics.clickhouse.insert_max_seconds'),
        ]);

        $this->clickhouse->call(static fn (Connection $connection) => $connection->insertUsingFormat(
            "INSERT INTO {$dataset->value} ({$columns}) SETTINGS {$settings} FORMAT JSONEachRow",
            $data,
        ));
    }

    public function existing(Dataset $dataset, array $rows): array
    {
        $found = [];
        foreach (array_chunk($rows, 4000) as $chunk) {
            $ids = array_values(array_filter(array_column($chunk, 'event_id'), static fn ($id) => is_string($id) && Str::isUuid($id)));
            if ($ids === []) {
                continue;
            }
            // The hours lead to few parts and granules; without them every row ever stored would be read.
            $times = array_column($chunk, 'occurred_at');
            $hours = array_unique(array_map(static fn ($time) => substr($time, 0, 13) . ':00:00', $times));
            $where = 'occurred_at >= ? AND occurred_at <= ?';
            $bindings = [min($times), max($times)];
            if (count($hours) <= 48) {
                $where .= ' AND toStartOfHour(occurred_at) IN (' . implode(', ', array_fill(0, count($hours), "toDateTime(?, 'UTC')")) . ')';
                array_push($bindings, ...array_values($hours));
            }
            $tenants = array_values(array_unique(array_column($chunk, 'tenant_id')));
            if (count($tenants) <= 50) {
                $where .= ' AND tenant_id IN (' . implode(', ', array_fill(0, count($tenants), '?')) . ')';
                array_push($bindings, ...$tenants);
            }
            $seconds = (int) config('analytics.clickhouse.insert_max_seconds');
            $stored = $this->clickhouse->call(static fn (Connection $connection) => $connection->select(
                "SELECT DISTINCT toString(event_id) AS id FROM {$dataset->value} WHERE {$where} AND event_id IN ('" . implode("', '", $ids) . "') SETTINGS max_execution_time = {$seconds}",
                $bindings,
            ));
            array_push($found, ...array_column($stored, 'id'));
        }

        return $found;
    }
}
