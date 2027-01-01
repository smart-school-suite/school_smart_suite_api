<?php

namespace App\AnalyticsEngine\Facades;

use App\AnalyticsEngine\AnalyticsManager;
use Illuminate\Support\Facades\Facade;

/**
 * @method static void track(string $name, array $properties = [], array $context = [], int $version = 1, ?string $eventId = null, ?\DateTimeInterface $occurredAt = null)
 * @method static void trackMany(array $events)
 * @method static void critical(string $name, array $properties = [], array $context = [], int $version = 1, ?string $eventId = null)
 * @method static void increment(string $metric, int|float $by = 1, array $labels = [])
 * @method static void gauge(string $metric, int|float $value, array $labels = [], string $unit = '')
 * @method static void timing(string $metric, float $milliseconds, array $labels = [])
 * @method static void recordMetric(string $metric, int|float $value, string $kind = 'gauge', string $unit = '', array $labels = [])
 * @method static void exception(\Throwable $e, array $context = [])
 * @method static void recordHttpRequest(string $method, string $route, int $status, float $durationMs, int $requestBytes = 0, int $responseBytes = 0, array $context = [], ?\DateTimeInterface $occurredAt = null)
 * @method static void flush()
 *
 * @see AnalyticsManager
 */
class Analytics extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return AnalyticsManager::class;
    }
}
