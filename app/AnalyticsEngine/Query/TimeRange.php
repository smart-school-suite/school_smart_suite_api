<?php

namespace App\AnalyticsEngine\Query;

use App\AnalyticsEngine\Enums\Bucket;
use DateTimeImmutable;
use Illuminate\Support\Carbon;
use Throwable;

/** A period [from, to) in whole UTC buckets of one size. */
final readonly class TimeRange
{
    private const PERIODS = ['1h' => 3600, '3h' => 10800, '24h' => 86400, '7d' => 604800, '14d' => 1209600, '30d' => 2592000, '90d' => 7776000, '365d' => 31536000];

    private function __construct(public int $from, public int $to, public Bucket $bucket) {}

    /** @return string[] */
    public static function periods(): array
    {
        return array_keys(self::PERIODS);
    }

    /**
     * Either a period ending now ("24h") or two times. The ends are widened to
     * whole buckets, so a bucket is never shown half counted.
     *
     * @throws InvalidQuery
     */
    public static function parse(?string $period = null, ?string $from = null, ?string $to = null, ?string $interval = null): self
    {
        $now = Carbon::now()->getTimestamp();
        if ($from !== null || $to !== null) {
            $start = self::time($from ?? '', 'from');
            $end = $to === null ? $now : self::time($to, 'to');
        } else {
            $seconds = self::PERIODS[$period ?? '24h'] ?? throw new InvalidQuery('Unknown period. Use: ' . implode(', ', self::periods()) . '.');
            [$start, $end] = [$now - $seconds, $now];
        }
        $end = min($end, $now + 1);
        if ($start >= $end) {
            throw new InvalidQuery('The period must begin before it ends, and not in the future.');
        }
        if ($end - $start > config('analytics.query.max_range_days') * 86400) {
            throw new InvalidQuery('The period is longer than ' . config('analytics.query.max_range_days') . ' days.');
        }

        $bucket = $interval === null ? Bucket::forRange($end - $start) : Bucket::tryFrom($interval);
        if ($bucket === null || $bucket === Bucket::Second) {
            throw new InvalidQuery('Unknown interval. Use: minute, five_minute, hour, day.');
        }
        if (($end - $start) / $bucket->seconds() > config('analytics.query.max_points')) {
            throw new InvalidQuery('This interval is too fine for the period.');
        }

        return new self($bucket->floor($start), $bucket->ceil($end), $bucket);
    }

    /** A period the engine itself asks for. */
    public static function between(int $from, int $to, Bucket $bucket): self
    {
        return new self($bucket->floor($from), $bucket->ceil($to), $bucket);
    }

    /** The same period in buckets of another size, widened where needed. */
    public function in(Bucket $bucket): self
    {
        return new self($bucket->floor($this->from), $bucket->ceil($this->to), $bucket);
    }

    /** @return int[] the start of each bucket between two times */
    public function starts(?int $from = null, ?int $to = null): array
    {
        [$from, $to] = [$from ?? $this->from, $to ?? $this->to];

        // Not range(): it refuses a step longer than the span, so a single bucket.
        $starts = [];
        for ($start = $from; $start < $to; $start += $this->bucket->seconds()) {
            $starts[] = $start;
        }

        return $starts;
    }

    public function toArray(): array
    {
        return ['from' => self::iso($this->from), 'to' => self::iso($this->to), 'interval' => $this->bucket->value];
    }

    public static function iso(int $timestamp): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $timestamp);
    }

    private static function time(string $value, string $field): int
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2}))?$/', $value)) {
            try {
                return (new DateTimeImmutable($value, new \DateTimeZone('UTC')))->getTimestamp();
            } catch (Throwable) {
                // Falls through to the message.
            }
        }
        throw new InvalidQuery("The field [{$field}] must be a date (2026-01-31, UTC) or a time with an offset (2026-01-31T08:00:00Z).");
    }
}
