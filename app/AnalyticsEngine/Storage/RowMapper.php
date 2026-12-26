<?php

namespace App\AnalyticsEngine\Storage;

use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Live\LatencyHistogram;
use InvalidArgumentException;

/**
 * Turns a buffered event into a row of its table (database/clickhouse).
 * Properties with a column of their own go there; the rest stay in "properties".
 */
class RowMapper
{
    /** dataset => [property => type]; the column has the name of the property. */
    private const COLUMNS = [
        'http_requests' => ['method' => 'string', 'route' => 'string', 'status' => 'int', 'duration_ms' => 'float', 'request_bytes' => 'int', 'response_bytes' => 'int'],
        'application_events' => [],
        'application_errors' => ['exception' => 'string', 'code' => 'string', 'fingerprint' => 'string', 'location' => 'string', 'origin' => 'string', 'message' => 'string'],
        'background_jobs' => ['job' => 'string', 'job_id' => 'string', 'queue' => 'string', 'connection' => 'string', 'attempt' => 'int', 'duration_ms' => '?float', 'wait_ms' => '?float', 'exception' => 'string'],
        'database_metrics' => [
            'connection' => 'string', 'driver' => 'string', 'origin' => 'string', 'query_count' => 'int', 'slow_count' => 'int', 'duration_ms' => 'float', 'max_ms' => 'float',
            'transaction_count' => 'int', 'transaction_ms' => 'float', 'rollback_count' => 'int', 'fingerprint' => 'string', 'statement' => 'string', 'error_code' => 'string',
        ],
        'notification_events' => ['channel' => 'string', 'notification' => 'string', 'notification_id' => 'string', 'provider' => 'string', 'error_code' => 'string', 'latency_ms' => '?float'],
        'scheduler_events' => [
            'engine' => 'string', 'run_id' => 'string', 'duration_ms' => '?float', 'courses' => '?int', 'teachers' => '?int', 'rooms' => '?int', 'slots' => '?int',
            'unplaced' => '?int', 'score' => '?float', 'hard_violations' => '?int', 'soft_violations' => '?int',
        ],
        'system_metrics' => ['kind' => 'string', 'value' => 'float', 'unit' => 'string', 'labels' => 'map'],
    ];

    /** @throws InvalidArgumentException when the record is not an event */
    public function row(Dataset $dataset, string $payload): array
    {
        $event = json_decode($payload, true);
        if (! is_array($event) || ! isset($event['event_id'], $event['event_name'], $event['occurred_at'], $event['received_at'])) {
            throw new InvalidArgumentException('The record is not an analytics event.');
        }

        $row = [
            'event_id' => $event['event_id'],
            'event_name' => $event['event_name'],
            'event_version' => (int) ($event['event_version'] ?? 1),
            'occurred_at' => self::time($event['occurred_at']),
            'received_at' => self::time($event['received_at']),
        ];
        foreach (['tenant_id', 'school_branch_id', 'user_id', 'user_type', 'session_id', 'source', 'environment', 'application', 'application_version', 'trace_id'] as $column) {
            $row[$column] = (string) ($event[$column] ?? '');
        }

        $properties = $event['properties'] ?? [];
        foreach (self::COLUMNS[$dataset->value] as $column => $type) {
            $row[$column] = self::cast($properties[$column] ?? null, $type);
            unset($properties[$column]);
        }
        if ($dataset === Dataset::ApplicationEvents) {
            $row['event_category'] = (string) ($event['event_category'] ?? '');
        }
        if ($dataset === Dataset::HttpRequests) {
            $row['latency_bucket'] = LatencyHistogram::bucket($row['duration_ms']);
        }
        $row['properties'] = json_encode((object) $properties, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $row;
    }

    private static function cast(mixed $value, string $type): mixed
    {
        if ($type[0] === '?') {
            return $value === null ? null : self::cast($value, substr($type, 1));
        }

        return match ($type) {
            'int' => max(0, (int) $value),
            'float' => (float) $value,
            // An empty PHP array would be sent as a JSON list, which is no map.
            'map' => (object) array_map('strval', (array) $value),
            default => is_scalar($value) ? (string) $value : '',
        };
    }

    /** "2026-12-26T08:30:00.123Z" => "2026-12-26 08:30:00.123", read as UTC by the column type. */
    private static function time(string $iso): string
    {
        if (! preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2}:\d{2}\.\d{3})Z$/', $iso, $match)) {
            throw new InvalidArgumentException('The record has a malformed time.');
        }

        return "{$match[1]} {$match[2]}";
    }
}
