<?php

namespace App\AnalyticsEngine\Enums;

/** Size of a time bucket. Buckets are aligned to UTC and named by their start. */
enum Bucket: string
{
    case Second = 'second';
    case Minute = 'minute';
    case FiveMinute = 'five_minute';
    case Hour = 'hour';
    case Day = 'day';

    public function seconds(): int
    {
        return match ($this) {
            self::Second => 1,
            self::Minute => 60,
            self::FiveMinute => 300,
            self::Hour => 3600,
            self::Day => 86400,
        };
    }

    public function floor(int $timestamp): int
    {
        return intdiv($timestamp, $this->seconds()) * $this->seconds();
    }

    public function ceil(int $timestamp): int
    {
        return $this->floor($timestamp + $this->seconds() - 1);
    }

    /** Seconds Redis keeps the bucket; 0 when this size is not kept live. */
    public function liveTtl(): int
    {
        return (int) config("analytics.live.buckets.{$this->value}.ttl", 0);
    }

    /** Whether live buckets of this size are kept for a scope level (platform, tenant, branch). */
    public function keptFor(string $level): bool
    {
        $scopes = config("analytics.live.buckets.{$this->value}.scopes");

        return $this->liveTtl() > 0 && ($scopes === null || in_array($level, $scopes, true));
    }

    /** The size that gives a readable series for a range. */
    public static function forRange(int $seconds): self
    {
        return match (true) {
            $seconds <= 3 * 3600 => self::Minute,
            $seconds <= 86400 => self::FiveMinute,
            $seconds <= 14 * 86400 => self::Hour,
            default => self::Day,
        };
    }
}
