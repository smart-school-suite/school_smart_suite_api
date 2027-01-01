<?php

namespace App\AnalyticsEngine\Reliability;

use App\AnalyticsEngine\Buffer\EventIngestor;
use App\AnalyticsEngine\Buffer\RedisEventBuffer;
use App\AnalyticsEngine\Enums\Bucket;
use App\AnalyticsEngine\Live\LiveKeys;
use App\AnalyticsEngine\Monitoring\Metrics;
use App\AnalyticsEngine\Support\AnalyticsRedis;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What the worker does besides moving batches. Every task is safe to run in
 * several workers at once, and one that fails does not stop the others.
 */
class Maintenance
{
    /** Task => seconds between runs in one worker. */
    private const TASKS = ['outbox' => 1, 'server' => 5, 'memory' => 5, 'collectLosses' => 5, 'sweep' => 1, 'exportLosses' => 30, 'heartbeat' => 5];

    public const MEMORY_SHED = 1;
    public const MEMORY_STOP_LIVE = 2;

    /** @var array<string, float> */
    private array $ranAt = [];
    private array $failed = [];
    private array $info = [];
    private array $worker;

    public function __construct(
        private readonly string $stateFile,
        private readonly AnalyticsRedis $redis,
        private readonly LiveKeys $live,
        private readonly Outbox $outbox,
        private readonly LossLedger $losses,
        private readonly Metrics $metrics,
        private readonly Container $app,
    ) {
        $this->worker = ['host' => (string) gethostname(), 'pid' => getmypid(), 'started_at' => time(), 'batches' => 0, 'failures' => 0];
    }

    /** Runs what is due. */
    public function tick(bool $all = false): void
    {
        foreach (self::TASKS as $task => $seconds) {
            if (! $all && microtime(true) - ($this->ranAt[$task] ?? 0) < $seconds) {
                continue;
            }
            $this->ranAt[$task] = microtime(true);
            try {
                $this->{$task}();
                unset($this->failed[$task]);
            } catch (Throwable $e) {
                // Once per outage, not once per second.
                if (! isset($this->failed[$task])) {
                    Log::warning('An analytics maintenance task failed.', ['task' => $task, 'error' => class_basename($e) . ': ' . mb_substr($e->getMessage(), 0, 300)]);
                }
                $this->failed[$task] = true;
            }
        }
    }

    public function processed(int $batches, int $failures): void
    {
        $this->worker['batches'] += $batches;
        $this->worker['failures'] += $failures;
    }

    public function leave(): void
    {
        try {
            $this->redis->connection()->command('hDel', [$this->redis->key('workers'), $this->worker['host'] . ':' . $this->worker['pid']]);
        } catch (Throwable) {
            // The health report ignores workers that went quiet.
        }
    }

    private function outbox(): void
    {
        if (! $this->outbox->enabled()) {
            return;
        }
        if (config('analytics.driver') === 'redis') {
            // One relay at a time. Not needed for correctness: event ids are. It saves double work.
            $lock = $this->redis->key('outbox', 'relay');
            if (! $this->redis->connection()->command('set', [$lock, '1', ['nx', 'ex' => 60]])) {
                return;
            }
        }
        try {
            // After an outage many rows wait. Short enough that batches are not held up.
            $until = microtime(true) + 2;
            do {
                $round = $this->outbox->relay($this->app->make(EventIngestor::class));
                foreach ($round as $name => $count) {
                    $done[$name] = ($done[$name] ?? 0) + $count;
                }
            } while (array_sum($round) >= (int) config('analytics.outbox.batch') && microtime(true) < $until);
        } finally {
            if (isset($lock)) {
                $this->redis->connection()->command('del', [$lock]);
            }
        }
        $this->metrics->add(['outbox_relayed' => $done['relayed'], 'outbox_confirmed' => $done['confirmed'], 'outbox_recovered' => $done['recovered']]);
    }

    /** Notices that Redis restarted or that another server answers, which may have cost its last second. */
    private function server(): void
    {
        if (config('analytics.driver') !== 'redis') {
            return;
        }
        $this->info = $this->redis->connection()->command('info') ?: [];
        $id = (string) ($this->info['run_id'] ?? '');
        if ($id === '') {
            return;
        }
        clearstatcache(true, $this->stateFile);
        $seenAt = @filemtime($this->stateFile) ?: null;
        $known = $this->redis->connection()->command('getSet', [$this->redis->key('server'), $id])
            ?: (@file_get_contents($this->stateFile) ?: null);
        @file_put_contents($this->stateFile, $id, LOCK_EX);
        if ($known === null || $known === $id) {
            return;
        }

        foreach (array_unique([Bucket::Hour->floor($seenAt ?? time()), Bucket::Hour->floor(time())]) as $hour) {
            $this->losses->addCount(null, $hour, 0, LossLedger::REDIS_RESTARTED);
        }
        // Its counters may lack events that ClickHouse has: count anew, and let
        // reports use ClickHouse and the buffer for the time before.
        $epoch = $this->redis->connection()->command('get', [$this->live->epoch()]);
        if ($epoch) {
            $this->app->make(RedisEventBuffer::class)->forgetEpoch((string) $epoch);
        }
        $this->metrics->add(['redis_restarts' => 1]);
        Log::warning('The analytics Redis restarted or was replaced. Events of its last second may be missing; those in the outbox will be sent again.');
    }

    /** Backpressure before Redis is full: first sheddable events are left out, then live counting stops. */
    private function memory(): void
    {
        if (config('analytics.driver') !== 'redis') {
            return;
        }
        $limit = (int) ($this->info['maxmemory'] ?? 0) ?: (int) config('analytics.redis.memory_limit_mb') * 1048576;
        $share = $limit > 0 ? (int) ($this->info['used_memory'] ?? 0) / $limit : 0;
        $level = match (true) {
            $share >= config('analytics.redis.stop_live_at') => self::MEMORY_STOP_LIVE,
            $share >= config('analytics.redis.shed_at') => self::MEMORY_SHED,
            default => 0,
        };
        $key = $this->redis->key('pressure');
        if ($level === 0) {
            $this->redis->connection()->command('del', [$key]);
        } else {
            $this->redis->connection()->command('setex', [$key, 30, (string) $level]);
        }
    }

    private function collectLosses(): void
    {
        if (config('analytics.driver') === 'redis') {
            $this->losses->collect();
        }
    }

    private function exportLosses(): void
    {
        if (config('analytics.driver') === 'redis') {
            $this->losses->export();
        }
    }

    /** Deletes the counters of ended epochs in small steps. */
    private function sweep(): void
    {
        if (config('analytics.driver') === 'redis') {
            $this->redis->script('sweep', [$this->live->retired(), $this->live->manifest(), $this->live->epoch()], [500]);
        }
    }

    private function heartbeat(): void
    {
        if (config('analytics.driver') !== 'redis') {
            return;
        }
        $key = $this->redis->key('workers');
        $connection = $this->redis->connection();
        $connection->command('hSet', [$key, $this->worker['host'] . ':' . $this->worker['pid'], json_encode($this->worker + ['seen_at' => time(), 'memory_mb' => (int) (memory_get_usage(true) / 1048576)])]);
        foreach ($connection->command('hGetAll', [$key]) ?: [] as $name => $json) {
            if ((json_decode($json, true)['seen_at'] ?? 0) < time() - 600) {
                $connection->command('hDel', [$key, $name]);
            }
        }
    }
}
