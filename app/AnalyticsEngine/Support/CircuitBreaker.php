<?php

namespace App\AnalyticsEngine\Support;

/**
 * Remembers on this server that a store just failed, so the next requests skip
 * it instead of each waiting for a timeout. A file, because PHP-FPM shares no
 * memory between requests and the cache may be the very thing that is down.
 *
 * Once the pause is over one caller at a time tries again; the others keep
 * skipping until it reports success with reset().
 */
class CircuitBreaker
{
    public function __construct(private readonly string $file) {}

    public function open(): bool
    {
        if (! $this->tripped()) {
            return false;
        }
        if ($this->fresh()) {
            return true;
        }
        $handle = @fopen($this->file, 'c');
        if ($handle === false) {
            return false;
        }
        try {
            if (! flock($handle, LOCK_EX | LOCK_NB) || $this->fresh()) {
                return true;
            }
            touch($this->file); // This caller probes; the rest wait another round.

            return false;
        } finally {
            fclose($handle);
        }
    }

    /** Whether the last thing known is a failure. Unlike open(), asks for no probe. */
    public function tripped(): bool
    {
        clearstatcache(true, $this->file);

        return is_file($this->file);
    }

    public function trip(): void
    {
        @touch($this->file);
    }

    public function reset(): void
    {
        if ($this->tripped()) {
            @unlink($this->file);
        }
    }

    private function fresh(): bool
    {
        clearstatcache(true, $this->file);
        $at = @filemtime($this->file);

        return $at !== false && time() - $at < (int) config('analytics.redis.circuit_seconds');
    }
}
