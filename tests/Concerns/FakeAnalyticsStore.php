<?php

namespace Tests\Concerns;

use App\AnalyticsEngine\Contracts\AnalyticsStore;
use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Storage\StoreRejected;
use App\AnalyticsEngine\Storage\StoreUnavailable;
use RuntimeException;

/** Behaves like ClickHouse towards the worker: ignores a repeated token, and fails on demand. */
class FakeAnalyticsStore implements AnalyticsStore
{
    /** @var array<string, int> event id => times stored */
    public array $stored = [];
    /** @var string[] */
    public array $tokens = [];
    /** null, "down", "timeout_after_storing", "crash_after_storing", "crash_before_storing" */
    public ?string $mode = null;
    /** @var string[] event ids it refuses */
    public array $refuses = [];
    public int $inserts = 0;

    public function insert(Dataset $dataset, array $rows, string $token): void
    {
        $this->inserts++;
        if ($rows === []) {
            return;
        }
        match ($this->mode) {
            'down' => throw new StoreUnavailable('down'),
            'crash_before_storing' => throw new RuntimeException('the worker was killed'),
            default => null,
        };
        if (array_intersect(array_column($rows, 'event_id'), $this->refuses) !== []) {
            throw new StoreRejected('Cannot parse input', 27);
        }
        if (! in_array($token, $this->tokens, true)) {
            $this->tokens[] = $token;
            foreach ($rows as $row) {
                $this->stored[$row['event_id']] = ($this->stored[$row['event_id']] ?? 0) + 1;
            }
        }
        match ($this->mode) {
            'timeout_after_storing' => throw new StoreUnavailable('timed out'),
            'crash_after_storing' => throw new RuntimeException('the worker was killed'),
            default => null,
        };
    }

    public function existing(Dataset $dataset, array $rows): array
    {
        if ($this->mode === 'down') {
            throw new StoreUnavailable('down');
        }

        return array_values(array_intersect(array_column($rows, 'event_id'), array_keys($this->stored)));
    }
}
