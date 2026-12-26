<?php

namespace App\AnalyticsEngine\Live;

use App\AnalyticsEngine\Enums\Bucket;
use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Events\AnalyticsEvent;
use App\AnalyticsEngine\Query\AnalyticsScope;

/**
 * Says what one event adds to the live read model, as a list of small
 * operations. The buffer applies them in the same atomic script that stores the
 * event, so an event counts once or not at all.
 *
 * Operations: [type, key, ttl, ...]
 *   h  counters hash      [fields => increments]
 *   b  breakdown hash     member, [measure => increment], max fields
 *   u  unique users (HLL) member
 *   a  active users       member, score, oldest score kept
 *   g  gauge              field, value, max fields
 *
 * MetricsRepository computes the same measures from ClickHouse: change both together.
 */
class LiveProjector
{
    /** Separates member and measure in a breakdown field; stripped from members. */
    public const SEPARATOR = "\x1f";

    public function __construct(private readonly LiveKeys $keys) {}

    public function operations(AnalyticsEvent $event): array
    {
        if (! config('analytics.live.enabled')) {
            return [];
        }

        $operations = [];
        $time = $event->occurredAt->getTimestamp();
        $now = $event->receivedAt->getTimestamp();
        $counters = $this->counters($event);
        $breakdowns = $this->breakdowns($event);
        $scopes = $this->scopes($event);

        foreach ($scopes as $scope) {
            if ($counters !== []) {
                foreach (Bucket::cases() as $bucket) {
                    $start = $bucket->floor($time);
                    // A bucket the reader already takes from ClickHouse is not recreated.
                    if ($bucket->keptFor($scope->level) && $start + $bucket->liveTtl() > $now) {
                        $operations[] = ['h', $this->keys->counters($scope, $bucket, $start), $bucket->liveTtl(), $counters];
                    }
                }
            }

            $hour = Bucket::Hour->floor($time);
            $ttl = (int) config('analytics.live.breakdown_ttl');
            if ($hour + $ttl > $now) {
                foreach ($breakdowns as [$dimension, $member, $measures, $level]) {
                    if ($level === null || $level === $scope->level) {
                        $operations[] = ['b', $this->keys->breakdown($dimension, $scope, $hour), $ttl, $this->member($member), $measures, (int) config('analytics.live.breakdown_max_members')];
                    }
                }
            }

            if ($event->dataset() === Dataset::HttpRequests && $event->userId !== null) {
                $this->addUser($operations, $scope, $event, $time, $now);
            }
        }

        if ($event->dataset() === Dataset::SystemMetrics && ($event->properties['kind'] ?? null) === 'gauge') {
            $operations[] = ['g', $this->keys->gauges(), 86400, $this->member($this->metricMember($event)), (string) json_encode(['value' => $event->properties['value'], 'at' => $time]), (int) config('analytics.live.max_gauges')];
        }
        if ($operations !== [] && $event->dataset() !== Dataset::SystemMetrics) {
            foreach ($scopes as $scope) {
                $operations[] = ['a', $this->keys->scopes(), 86400, $scope->key(), (string) $time, (string) ($now - 86400)];
            }
        }

        return $operations;
    }

    /** @return AnalyticsScope[] */
    private function scopes(AnalyticsEvent $event): array
    {
        return array_values(array_filter([
            AnalyticsScope::platform(),
            $event->tenantId !== null ? AnalyticsScope::tenant($event->tenantId) : null,
            $event->schoolBranchId !== null ? AnalyticsScope::branch($event->schoolBranchId) : null,
        ]));
    }

    private function addUser(array &$operations, AnalyticsScope $scope, AnalyticsEvent $event, int $time, int $now): void
    {
        $dayTtl = Bucket::Day->liveTtl();
        $day = Bucket::Day->floor($time);
        if ($dayTtl > 0 && $day + $dayTtl > $now) {
            $operations[] = ['u', $this->keys->uniqueUsers($scope, $day), $dayTtl, $event->userId];
        }

        $longest = 60 * max(config('analytics.active_users.windows') ?: [15]);
        if ($time > $now - $longest) {
            $member = "{$event->userType}:{$event->userId}";
            foreach (['all', 'app:' . ($event->application ?? 'unknown'), 'type:' . ($event->userType ?? 'unknown')] as $filter) {
                $operations[] = ['a', $this->keys->activeUsers($scope, $filter), $longest, $member, (string) $time, (string) ($now - $longest)];
            }
        }
    }

    /** @return array<string, string> measure => increment, both additive over time */
    private function counters(AnalyticsEvent $event): array
    {
        $p = $event->properties;

        return self::increments(match ($event->dataset()) {
            Dataset::HttpRequests => [
                'http_total' => 1,
                'http_4xx' => (int) ($p['status'] >= 400 && $p['status'] < 500),
                'http_5xx' => (int) ($p['status'] >= 500),
                'http_us' => self::micros($p['duration_ms']),
                'http_lat_' . LatencyHistogram::bucket($p['duration_ms']) => 1,
            ],
            Dataset::ApplicationEvents => ['events' => 1],
            Dataset::ApplicationErrors => ['errors' => 1],
            Dataset::BackgroundJobs => [
                self::suffix($event) => 1,
                'job_us' => self::micros($p['duration_ms'] ?? null),
                'job_wait_us' => self::micros($p['wait_ms'] ?? null),
            ],
            Dataset::NotificationEvents => [self::suffix($event) => 1],
            Dataset::SchedulerEvents => [self::suffix($event) => 1, 'scheduler_us' => self::micros($p['duration_ms'] ?? null)],
            Dataset::DatabaseMetrics => [
                'db_queries' => (int) ($p['query_count'] ?? 0),
                'db_us' => self::micros($event->eventName === 'database.summary' ? $p['duration_ms'] : null),
                'db_slow' => (int) ($p['slow_count'] ?? 0),
                'db_errors' => (int) ($event->eventName === 'database.error'),
            ],
            Dataset::SystemMetrics => [],
        });
    }

    /** @return array<array{string, string, array<string, string>, ?string}> dimension, member, measures, only at level */
    private function breakdowns(AnalyticsEvent $event): array
    {
        $p = $event->properties;
        $list = [];

        switch ($event->dataset()) {
            case Dataset::HttpRequests:
                $measures = self::increments([
                    'total' => 1,
                    '4xx' => (int) ($p['status'] >= 400 && $p['status'] < 500),
                    '5xx' => (int) ($p['status'] >= 500),
                    'us' => self::micros($p['duration_ms']),
                ]);
                $list[] = ['endpoints', "{$p['method']} {$p['route']}", $measures, null];
                $list[] = ['statuses', (string) $p['status'], ['total' => '1'], null];
                $list[] = ['applications', $event->application ?? 'unknown', $measures, null];
                if ($event->tenantId !== null) {
                    $list[] = ['tenants', $event->tenantId, $measures, AnalyticsScope::PLATFORM];
                }
                if ($event->schoolBranchId !== null) {
                    $list[] = ['branches', $event->schoolBranchId, $measures, AnalyticsScope::TENANT];
                }
                break;
            case Dataset::ApplicationEvents:
                $list[] = ['features', $event->eventName, ['total' => '1'], null];
                break;
            case Dataset::ApplicationErrors:
                $list[] = ['errors', (string) $p['exception'], ['total' => '1'], null];
                break;
            case Dataset::BackgroundJobs:
                $list[] = ['jobs', (string) $p['job'], self::increments([
                    self::suffix($event, '') => 1,
                    'us' => self::micros($p['duration_ms'] ?? null),
                    'wait_us' => self::micros($p['wait_ms'] ?? null),
                ]), null];
                break;
            case Dataset::NotificationEvents:
                $list[] = ['notifications', (string) ($p['channel'] ?? 'unknown'), [self::suffix($event, '') => '1'], null];
                break;
            case Dataset::SchedulerEvents:
                $list[] = ['scheduler', (string) ($p['engine'] ?? 'unknown'), self::increments([self::suffix($event, '') => 1, 'us' => self::micros($p['duration_ms'] ?? null)]), null];
                break;
            case Dataset::DatabaseMetrics:
                $list[] = ['database', (string) ($p['connection'] ?? 'unknown'), $this->counters($event), AnalyticsScope::PLATFORM];
                break;
            case Dataset::SystemMetrics:
                if ($p['kind'] === 'counter') {
                    $list[] = ['metrics', $this->metricMember($event), ['total' => (string) (int) round($p['value'])], null];
                } elseif ($p['kind'] === 'timing') {
                    $list[] = ['metrics', $this->metricMember($event), self::increments(['total' => 1, 'us' => self::micros($p['value'])]), null];
                }
                break;
        }

        return array_filter($list, static fn ($item) => $item[2] !== []);
    }

    /** "queue.backlog{queue=push}" */
    private function metricMember(AnalyticsEvent $event): string
    {
        $labels = $event->properties['labels'] ?? [];
        ksort($labels);

        return $event->eventName . ($labels === [] ? '' : '{' . implode(',', array_map(static fn ($k, $v) => "{$k}={$v}", array_keys($labels), $labels)) . '}');
    }

    private function member(string $member): string
    {
        return mb_substr(str_replace(self::SEPARATOR, '', $member), 0, 200);
    }

    /** "notification.provider_accepted" => "notification_provider_accepted" (or without the prefix). */
    private static function suffix(AnalyticsEvent $event, ?string $prefix = null): string
    {
        [$first, $rest] = explode('.', $event->eventName, 2);

        return ($prefix ?? "{$first}_") . str_replace('.', '_', $rest);
    }

    private static function micros(int|float|null $milliseconds): int
    {
        return (int) round(max(0, $milliseconds ?? 0) * 1000);
    }

    /** Zero increments are left out. Strings, because Lua would round large numbers. */
    private static function increments(array $values): array
    {
        return array_map('strval', array_filter($values));
    }
}
