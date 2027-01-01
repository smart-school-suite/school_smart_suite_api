<?php

namespace App\AnalyticsEngine\Support;

/** The circuit breaker of report queries. The worker does not use it: it has its own retry delays. */
class ClickHouseBreaker extends CircuitBreaker {}
