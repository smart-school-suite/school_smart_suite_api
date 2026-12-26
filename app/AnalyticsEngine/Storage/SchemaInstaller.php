<?php

namespace App\AnalyticsEngine\Storage;

use ClickHouse\Laravel\Connection;
use InvalidArgumentException;

/**
 * Applies database/clickhouse/*.sql in order, once each, and keeps the TTLs in
 * line with the configured retention.
 *
 * Separate from "php artisan migrate" on purpose: that runs on every container
 * start against MySQL, and must not fail because ClickHouse is missing.
 */
class SchemaInstaller
{
    private const RAW_TIME = 'toDateTime(occurred_at)';

    public function __construct(private readonly ClickHouseConnection $clickhouse) {}

    /** @return array<string, string[]> file name => statements */
    public function files(): array
    {
        $files = [];
        foreach (glob(database_path('clickhouse/*.sql')) ?: [] as $path) {
            $files[basename($path, '.sql')] = $this->statements((string) file_get_contents($path));
        }

        return $files;
    }

    /** @return string[] names of the files not applied yet */
    public function pending(): array
    {
        return $this->clickhouse->call(function (Connection $connection) {
            $exists = $connection->select("SELECT count() AS n FROM system.tables WHERE database = currentDatabase() AND name = 'analytics_schema'");
            $applied = (int) $exists[0]['n'] === 0 ? [] : array_column($connection->select('SELECT DISTINCT name FROM analytics_schema'), 'name');

            return array_values(array_diff(array_keys($this->files()), $applied));
        });
    }

    /** @param callable(string): void $report @return int number of files applied */
    public function install(callable $report): int
    {
        $pending = $this->pending();
        $files = $this->files();

        return $this->clickhouse->call(function (Connection $connection) use ($pending, $files, $report) {
            $connection->statement("CREATE TABLE IF NOT EXISTS analytics_schema (name String, applied_at DateTime('UTC') DEFAULT now()) ENGINE = MergeTree ORDER BY name");
            foreach ($pending as $name) {
                // Statements use IF NOT EXISTS: a file that failed half way can run again.
                foreach ($files[$name] as $statement) {
                    $connection->statement($statement);
                }
                $connection->statement('INSERT INTO analytics_schema (name) VALUES (?)', [$name]);
                $report("Applied {$name}");
            }
            foreach ($this->retentions() as $table => $days) {
                $time = str_ends_with($table, '_hourly') ? 'hour' : self::RAW_TIME;
                $current = $connection->select('SELECT engine_full FROM system.tables WHERE database = currentDatabase() AND name = ?', [$table]);
                if ($current && ! str_contains($current[0]['engine_full'], "toIntervalDay({$days})")) {
                    // Existing parts follow at their next merge instead of being rewritten now.
                    $connection->statement("ALTER TABLE {$table} MODIFY TTL {$time} + INTERVAL {$days} DAY SETTINGS materialize_ttl_after_modify = 0");
                    $report("Retention of {$table} is now {$days} days");
                }
            }

            return count($pending);
        });
    }

    /** @return string[] */
    private function statements(string $sql): array
    {
        $sql = preg_replace('/^\s*--.*$/m', '', $sql);
        $sql = preg_replace_callback('/\{retention\.(\w+)\}/', fn ($match) => (string) ($this->retentions()[$match[1]]
            ?? throw new InvalidArgumentException("No retention is configured for [{$match[1]}].")), $sql);

        return array_values(array_filter(array_map('trim', explode(";\n", $sql . "\n"))));
    }

    /** @return array<string, int> */
    private function retentions(): array
    {
        return array_map(static fn ($days) => max(1, (int) $days), config('analytics.retention_days'));
    }
}
