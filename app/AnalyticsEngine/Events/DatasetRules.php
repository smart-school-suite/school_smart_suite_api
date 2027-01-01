<?php

namespace App\AnalyticsEngine\Events;

use App\AnalyticsEngine\Enums\Dataset;

/**
 * What the properties of each technical dataset must hold. The live projector
 * and the ClickHouse rows rely on it, whoever sent the event. Business events
 * carry whatever they like.
 */
final class DatasetRules
{
    private const REQUIRED = [
        'http_requests' => ['method', 'route', 'status', 'duration_ms'],
        'application_errors' => ['exception'],
        'background_jobs' => ['job'],
        'system_metrics' => ['kind', 'value'],
    ];

    private const NUMBERS = [
        'status', 'duration_ms', 'max_ms', 'wait_ms', 'latency_ms', 'value', 'request_bytes', 'response_bytes', 'attempt',
        'query_count', 'slow_count', 'transaction_count', 'transaction_ms', 'rollback_count',
        'courses', 'teachers', 'rooms', 'slots', 'unplaced', 'score', 'hard_violations', 'soft_violations', 'line',
    ];

    /** @throws InvalidAnalyticsEvent */
    public static function check(Dataset $dataset, string $event, array $properties): void
    {
        if ($dataset === Dataset::ApplicationEvents) {
            return;
        }
        foreach (self::REQUIRED[$dataset->value] ?? [] as $key) {
            if (! isset($properties[$key]) || $properties[$key] === '') {
                throw new InvalidAnalyticsEvent("Event [{$event}] needs the property [{$key}].");
            }
        }
        foreach (self::NUMBERS as $key) {
            if (isset($properties[$key]) && ! is_int($properties[$key]) && ! is_float($properties[$key])) {
                throw new InvalidAnalyticsEvent("The property [{$key}] of event [{$event}] must be a number.");
            }
        }
        foreach ($properties['labels'] ?? [] as $label) {
            if (! is_scalar($label)) {
                throw new InvalidAnalyticsEvent("The labels of event [{$event}] must be plain values.");
            }
        }
    }
}
