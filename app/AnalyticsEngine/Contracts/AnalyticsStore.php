<?php

namespace App\AnalyticsEngine\Contracts;

use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Storage\StoreRejected;
use App\AnalyticsEngine\Storage\StoreUnavailable;

/** Long-term storage, written in batches only. */
interface AnalyticsStore
{
    /**
     * @param array<int, array<string, mixed>> $rows
     * @param string $token the same for every attempt at the same rows, so a repeat is ignored
     *
     * @throws StoreUnavailable try the same batch again later
     * @throws StoreRejected the store refuses these rows
     */
    public function insert(Dataset $dataset, array $rows, string $token): void;

    /**
     * Which of these rows are stored already, by event id.
     *
     * @param array<array<string, mixed>> $rows with at least event_id, occurred_at and tenant_id
     * @return string[] event ids
     *
     * @throws StoreUnavailable
     * @throws StoreRejected
     */
    public function existing(Dataset $dataset, array $rows): array;
}
