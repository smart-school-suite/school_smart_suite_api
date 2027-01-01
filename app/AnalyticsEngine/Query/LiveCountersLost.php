<?php

namespace App\AnalyticsEngine\Query;

use RuntimeException;

/** A live counter that should exist is missing or damaged. Its epoch has been ended: read again without it. */
class LiveCountersLost extends RuntimeException {}
