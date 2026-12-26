<?php

namespace App\AnalyticsEngine\Storage;

use App\AnalyticsEngine\Contracts\AnalyticsStore;
use App\AnalyticsEngine\Enums\Dataset;
use ClickHouse\Laravel\Connection;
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
}
