<?php

namespace App\AnalyticsEngine\Storage;

use RuntimeException;

/** ClickHouse answered and refused this batch. */
class StoreRejected extends RuntimeException {}
