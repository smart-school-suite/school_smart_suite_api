<?php

namespace App\AnalyticsEngine\Buffer;

use App\AnalyticsEngine\Enums\Dataset;

final readonly class Batch
{
    /**
     * @param int $attempt attempts that count towards retry.max_attempts, this one included
     * @param array<string, string> $records record id => event JSON
     * @param int $claims how often the batch was handed out; proves it is still ours
     * @param array<int, int> $late hour => records that had arrived late for it
     * @param int $missing records the batch had that the buffer no longer holds
     * @param string[]|null $known event ids found stored before the first insert; null: nobody looked yet
     */
    public function __construct(
        public string $id,
        public Dataset $dataset,
        public int $attempt,
        public array $records,
        public int $claims = 1,
        public array $late = [],
        public int $missing = 0,
        public ?array $known = null,
    ) {}
}
