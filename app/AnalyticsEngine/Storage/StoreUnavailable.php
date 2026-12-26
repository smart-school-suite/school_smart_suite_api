<?php

namespace App\AnalyticsEngine\Storage;

use RuntimeException;

/** ClickHouse cannot take data now (down, overloaded, not set up). The data is fine: keep it and retry. */
class StoreUnavailable extends RuntimeException {}
