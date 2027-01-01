<?php

namespace App\AnalyticsEngine\Query;

use InvalidArgumentException;

/** The question itself is wrong (period, interval...); the message is safe to show. */
class InvalidQuery extends InvalidArgumentException {}
