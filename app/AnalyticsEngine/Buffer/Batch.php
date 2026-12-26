<?php

namespace App\AnalyticsEngine\Buffer;

use App\AnalyticsEngine\Enums\Dataset;

final readonly class Batch
{
    /** @param array<string, string> $records record id => event JSON */
    public function __construct(
        public string $id,
        public Dataset $dataset,
        public int $attempt,
        public array $records,
    ) {}
}
