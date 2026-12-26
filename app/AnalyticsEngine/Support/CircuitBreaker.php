<?php

namespace App\AnalyticsEngine\Support;

/**
 * Remembers on this server that Redis just failed, so the next requests skip it
 * instead of each waiting for a timeout. A file, because PHP-FPM shares no
 * memory between requests and the cache may be the very thing that is down.
 */
class CircuitBreaker
{
    public function __construct(private readonly string $file) {}

    public function open(): bool
    {
        clearstatcache(true, $this->file);
        $openedAt = @filemtime($this->file);

        return $openedAt !== false && time() - $openedAt < (int) config('analytics.redis.circuit_seconds');
    }

    public function trip(): void
    {
        @touch($this->file);
    }

    public function reset(): void
    {
        if (is_file($this->file)) {
            @unlink($this->file);
        }
    }
}
