<?php

namespace App\AnalyticsEngine\Storage;

use RuntimeException;

/** ClickHouse cannot take data now (down, overloaded, not set up). The data is fine: keep it and retry. */
class StoreUnavailable extends RuntimeException
{
    /** The server answers; only this table or one of its columns is not installed yet. */
    public function concernsTable(): bool
    {
        return in_array($this->getCode(), [16, 60], true);
    }
}
