<?php

namespace App\AnalyticsEngine\Broadcasting;

use App\AnalyticsEngine\Enums\Report;
use App\AnalyticsEngine\Live\LiveKeys;
use App\AnalyticsEngine\Monitoring\Metrics;
use App\AnalyticsEngine\Query\AnalyticsReader;
use App\AnalyticsEngine\Query\AnalyticsScope;
use App\AnalyticsEngine\Query\LiveRepository;
use App\AnalyticsEngine\Query\TimeRange;
use App\AnalyticsEngine\Support\AnalyticsRedis;
use App\AnalyticsEngine\Support\RecordingGuard;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tells each active scope, at most once per cycle, that its numbers changed.
 * Never single events: the number of messages depends on scopes and interval,
 * not on traffic.
 *
 * Runs apart from ingestion, so a slow or failing Ably delays nothing else.
 */
class AnalyticsPublisher
{
    private readonly string $owner;

    public function __construct(
        private readonly AnalyticsReader $reader,
        private readonly LiveRepository $live,
        private readonly LiveKeys $keys,
        private readonly AnalyticsRedis $redis,
        private readonly Dispatcher $events,
        private readonly RecordingGuard $guard,
        private readonly Metrics $metrics,
    ) {
        $this->owner = Str::random(16);
    }

    /** One cycle; returns the number of messages sent. */
    public function publish(): int
    {
        return $this->guard->silently(function () {
            if (! $this->lead()) {
                return 0; // Another server publishes.
            }
            $levels = config('analytics.publishing.scopes');
            $limit = max(1, (int) config('analytics.publishing.max_scopes_per_cycle'));
            // Scopes stay listed for the length of the shown series, so theirs falls to zero too.
            $active = $this->live->activeScopes(Carbon::now()->getTimestamp() - 1200, $limit * 2);
            $sent = $failures = $failed = 0;

            foreach ($active as $key) {
                $scope = AnalyticsScope::fromKey($key);
                if (! in_array($scope->level, $levels, true)) {
                    continue;
                }
                try {
                    $sent += (int) $this->publishScope($scope);
                    $failures = 0;
                } catch (Throwable $e) {
                    Log::warning('Analytics could not be published.', ['scope' => $key, 'error' => class_basename($e) . ': ' . mb_substr($e->getMessage(), 0, 200)]);
                    $failed++;
                    if (++$failures >= 3) {
                        break; // Ably or Redis is down; the next cycle tries again.
                    }
                }
                if ($sent >= $limit) {
                    break;
                }
            }

            $this->metrics->add(['published' => $sent, 'publish_failures' => $failed]);

            return $sent;
        });
    }

    private function publishScope(AnalyticsScope $scope): bool
    {
        $snapshot = $this->reader->report(Report::Realtime, $scope, TimeRange::parse('1h'), 5);
        $parts = array_map(static fn ($part) => substr(sha1((string) json_encode($part)), 0, 12), array_diff_key($snapshot, ['seq' => 1, 'meta' => 1]));
        $key = $this->redis->key('publisher', 'last', $scope->key());
        $connection = $this->redis->connection();
        $before = json_decode((string) $connection->command('get', [$key]), true) ?: [];
        $changed = array_keys(array_diff_assoc($parts, $before));
        if ($changed === []) {
            return false;
        }
        $this->events->dispatch(new AnalyticsUpdated($scope, config('analytics.publishing.payload') === 'snapshot' ? $snapshot : [
            'seq' => $snapshot['seq'], 'changed' => $changed, 'complete' => $snapshot['meta']['complete'], 'generated_at' => $snapshot['meta']['generated_at'],
        ]));
        // After sending, so a failed message is sent again. Expires, so quiet scopes still get one now and then.
        $connection->command('setex', [$key, 300, json_encode($parts)]);

        return true;
    }

    /** One publisher at a time; if it stops, another takes over after a few intervals. */
    private function lead(): bool
    {
        $key = $this->redis->key('publisher', 'leader');
        $ttl = 30 + 3 * (int) config('analytics.publishing.interval_seconds');
        $connection = $this->redis->connection();
        if ($connection->command('set', [$key, $this->owner, ['nx', 'ex' => $ttl]])) {
            return true;
        }

        return $connection->command('get', [$key]) === $this->owner && $connection->command('expire', [$key, $ttl]);
    }

    /** Lets another publisher start at once. */
    public function resign(): void
    {
        try {
            $key = $this->redis->key('publisher', 'leader');
            if ($this->redis->connection()->command('get', [$key]) === $this->owner) {
                $this->redis->connection()->command('del', [$key]);
            }
        } catch (Throwable) {
            // It expires by itself.
        }
    }
}
