<?php

namespace App\AnalyticsEngine\Query;

/** A period of unbroken live counting. */
final readonly class LiveEpoch
{
    /** @param string $id as used in the names of its counters @param int $startedAt Unix time */
    public function __construct(public string $id, public int $startedAt) {}
}
