<?php

namespace Tests\Unit\Analytics;

use App\AnalyticsEngine\Enums\Bucket;
use App\AnalyticsEngine\Live\LatencyHistogram;
use App\AnalyticsEngine\Query\AnalyticsScope;
use App\AnalyticsEngine\Query\InvalidQuery;
use App\AnalyticsEngine\Query\SourcePlan;
use App\AnalyticsEngine\Query\TimeRange;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class TimeAndSourcesTest extends TestCase
{
    private int $now;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-26 12:34:56');
        $this->now = Carbon::now()->getTimestamp();
    }

    public function test_buckets_are_aligned_to_utc(): void
    {
        $this->assertSame('2026-12-26T12:30:00Z', TimeRange::iso(Bucket::FiveMinute->floor($this->now)));
        $this->assertSame('2026-12-26T13:00:00Z', TimeRange::iso(Bucket::Hour->ceil($this->now)));
        $this->assertSame('2026-12-26T00:00:00Z', TimeRange::iso(Bucket::Day->floor($this->now)));
    }

    public function test_a_period_is_widened_to_whole_buckets(): void
    {
        $range = TimeRange::parse('24h');
        $this->assertSame(['from' => '2026-12-25T12:30:00Z', 'to' => '2026-12-26T12:35:00Z', 'interval' => 'five_minute'], $range->toArray());
        $this->assertCount(289, $range->starts());
        $this->assertSame(Bucket::Day, TimeRange::parse('30d')->bucket);
    }

    public function test_impossible_periods_are_refused(): void
    {
        foreach ([['2y'], [null, '2026-12-27'], [null, '2020-01-01'], [null, 'yesterday'], ['30d', null, null, 'minute'], ['1h', null, null, 'second']] as $arguments) {
            try {
                TimeRange::parse(...$arguments);
                $this->fail('Accepted: ' . json_encode($arguments));
            } catch (InvalidQuery) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_every_instant_comes_from_exactly_one_store(): void
    {
        $scope = AnalyticsScope::platform();
        $long = SourcePlan::forCounters(TimeRange::parse(null, '2026-12-20', '2026-12-26T12:00:00Z', 'hour'), $scope, $this->now - 30 * 86400);
        $this->assertTrue($long->usesHistory() && $long->usesLive());
        // Hours are kept three days: 12:34:56 + margin, rounded up.
        $this->assertSame('2026-12-23T13:00:00Z', TimeRange::iso($long->boundary));

        $recent = SourcePlan::forCounters(TimeRange::parse('1h'), $scope, $this->now - 86400);
        $this->assertFalse($recent->usesHistory());

        $old = SourcePlan::forCounters(TimeRange::parse(null, '2026-11-01', '2026-11-03'), $scope, $this->now - 86400);
        $this->assertFalse($old->usesLive());
    }

    public function test_redis_is_not_trusted_for_time_before_it_began_counting(): void
    {
        $range = TimeRange::parse('1h');
        $this->assertFalse(SourcePlan::forCounters($range, AnalyticsScope::platform(), null)->usesLive());

        $restarted = SourcePlan::forCounters($range, AnalyticsScope::platform(), $this->now - 600);
        $this->assertSame('2026-12-26T12:26:00Z', TimeRange::iso($restarted->boundary), 'The clocks may differ by seconds.');
        $restarted = SourcePlan::forCounters($range, AnalyticsScope::platform(), $this->now - 610);
        $this->assertSame('2026-12-26T12:25:00Z', TimeRange::iso($restarted->boundary));
    }

    public function test_a_period_may_hold_a_single_bucket(): void
    {
        $day = TimeRange::parse(from: '2026-12-26', interval: 'day');
        $this->assertSame([$day->from], $day->starts());
    }

    public function test_percentiles_are_interpolated_from_the_histogram(): void
    {
        $this->assertNull(LatencyHistogram::percentile([], 0.95));
        $counts = array_fill(0, 17, 0);
        foreach (range(1, 100) as $ms) {
            $counts[LatencyHistogram::bucket($ms)]++;
        }
        $this->assertEqualsWithDelta(50, LatencyHistogram::percentile($counts, 0.5), 2);
        $this->assertEqualsWithDelta(95, LatencyHistogram::percentile($counts, 0.95), 2);
        $this->assertSame(10000.0, LatencyHistogram::percentile([16 => 5], 0.5));
    }
}
