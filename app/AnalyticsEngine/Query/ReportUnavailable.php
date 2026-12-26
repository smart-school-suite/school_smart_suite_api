<?php

namespace App\AnalyticsEngine\Query;

use RuntimeException;

/** Neither Redis nor ClickHouse could answer. */
class ReportUnavailable extends RuntimeException {}
