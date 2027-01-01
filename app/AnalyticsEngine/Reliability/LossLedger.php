<?php

namespace App\AnalyticsEngine\Reliability;

use App\AnalyticsEngine\Enums\Bucket;
use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Events\AnalyticsEvent;
use App\AnalyticsEngine\Storage\ClickHouseConnection;
use App\AnalyticsEngine\Support\AnalyticsRedis;
use ClickHouse\Laravel\Connection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Keeps count of what could not be kept: how many events of which dataset and
 * hour were given up, and why. Reports over such an hour say so.
 *
 * A loss is first noted in a file on this server, because Redis is often the
 * reason for it. The worker moves the file to Redis and Redis to ClickHouse.
 */
class LossLedger
{
    public const SHED = 'shed';
    public const REDIS_UNAVAILABLE = 'redis_unavailable';
    public const TOO_MANY_AT_ONCE = 'too_many_at_once';
    public const MISSING_FROM_BUFFER = 'missing_from_buffer';
    /** Redis restarted or another server took over: its last second may be gone. Events: unknown, entered as 0. */
    public const REDIS_RESTARTED = 'redis_restarted';
    public const ANY_DATASET = '*';

    public function __construct(
        private readonly string $file,
        private readonly AnalyticsRedis $redis,
        private readonly ClickHouseConnection $clickhouse,
    ) {}

    /** @param AnalyticsEvent[] $events */
    public function add(array $events, string $reason): void
    {
        $losses = [];
        foreach ($events as $event) {
            $field = self::field(Bucket::Hour->floor($event->occurredAt->getTimestamp()), $event->dataset()->value, $reason);
            $losses[$field] = ($losses[$field] ?? 0) + 1;
        }
        $this->note($losses);
    }

    public function addCount(?Dataset $dataset, int $hour, int $events, string $reason): void
    {
        $this->note([self::field($hour, $dataset->value ?? self::ANY_DATASET, $reason) => $events]);
    }

    /** Moves the file to Redis. */
    public function collect(): void
    {
        if (! is_file($this->file)) {
            return;
        }
        $this->locked(function (array $losses) {
            if ($losses === []) {
                return [];
            }
            $key = $this->redis->key('losses');
            // One transaction: all of the file or none of it.
            $done = $this->redis->connection()->transaction(static function ($redis) use ($key, $losses) {
                foreach ($losses as $field => $events) {
                    $redis->hIncrBy($key, $field, $events);
                }
            });
            if (! is_array($done) || in_array(false, $done, true)) {
                throw new \RuntimeException('Losses could not be written to Redis.');
            }

            return [];
        });
    }

    /** Moves what Redis holds to ClickHouse. Safe to repeat: the export keeps its id until it is done. */
    public function export(): int
    {
        $keys = [$this->redis->key('losses'), $this->redis->key('losses', 'export')];
        $flat = $this->redis->script('take_losses', $keys, [(string) Str::uuid7()]);
        $losses = array_column(array_chunk($flat ?: [], 2), 1, 0);
        $id = preg_replace('/[^\w\-]/', '', (string) ($losses['#'] ?? ''));
        unset($losses['#']);
        if ($id === '') {
            return 0;
        }
        if ($losses !== []) {
            $rows = array_map(static fn ($loss) => json_encode($loss), self::rows($losses));
            $this->clickhouse->call(static fn (Connection $connection) => $connection->insertUsingFormat(
                "INSERT INTO analytics_losses (hour, dataset, reason, events) SETTINGS insert_deduplication_token = '{$id}', async_insert = 0 FORMAT JSONEachRow",
                implode("\n", $rows),
            ));
        }
        $this->redis->script('drop_losses', [$this->redis->key('losses', 'export')], [$id]);

        return count($losses);
    }

    /** What is not in ClickHouse yet. @return array<array{hour: int, dataset: string, reason: string, events: int}> */
    public function pending(): array
    {
        $rows = [];
        foreach ([$this->redis->key('losses'), $this->redis->key('losses', 'export')] as $key) {
            $losses = $this->redis->connection()->command('hGetAll', [$key]) ?: [];
            unset($losses['#']);
            $rows = [...$rows, ...self::rows($losses)];
        }

        return $rows;
    }

    /** What only this server knows. @return array<array{hour: int, dataset: string, reason: string, events: int}> */
    public function local(): array
    {
        return self::rows(json_decode((string) @file_get_contents($this->file), true) ?: []);
    }

    private function note(array $losses): void
    {
        try {
            $this->locked(static function (array $known) use ($losses) {
                foreach ($losses as $field => $events) {
                    $known[$field] = ($known[$field] ?? 0) + $events;
                }

                return $known;
            });
        } catch (Throwable $e) {
            Log::error('Lost analytics events could not be entered in the loss ledger.', ['losses' => $losses, 'error' => $e->getMessage()]);
        }
    }

    /** @param callable(array): array $change */
    private function locked(callable $change): void
    {
        $handle = fopen($this->file, 'c+');
        try {
            flock($handle, LOCK_EX);
            $losses = json_decode((string) stream_get_contents($handle), true) ?: [];
            $changed = $change($losses);
            ftruncate($handle, 0);
            rewind($handle);
            if ($changed !== []) {
                fwrite($handle, json_encode($changed));
            }
        } finally {
            fclose($handle);
        }
    }

    private static function field(int $hour, string $dataset, string $reason): string
    {
        return "{$hour}|{$dataset}|{$reason}";
    }

    private static function rows(array $losses): array
    {
        $rows = [];
        foreach ($losses as $field => $events) {
            [$hour, $dataset, $reason] = array_pad(explode('|', (string) $field, 3), 3, '');
            $rows[] = ['hour' => (int) $hour, 'dataset' => $dataset, 'reason' => $reason, 'events' => (int) $events];
        }

        return $rows;
    }
}
