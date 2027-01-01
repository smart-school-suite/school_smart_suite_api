<?php

namespace App\AnalyticsEngine\Support;

/**
 * Keeps the engine from measuring itself. Everything it does (writing to Redis
 * and ClickHouse, its commands and jobs) runs inside silently(), and every
 * recorder and Analytics::track() do nothing while it is active.
 */
class RecordingGuard
{
    private int $depth = 0;

    public function recording(): bool
    {
        return $this->depth === 0;
    }

    /** @template T @param callable(): T $callback @return T */
    public function silently(callable $callback): mixed
    {
        $this->pause();
        try {
            return $callback();
        } finally {
            $this->resume();
        }
    }

    public function pause(): void
    {
        $this->depth++;
    }

    public function resume(): void
    {
        $this->depth = max(0, $this->depth - 1);
    }
}
