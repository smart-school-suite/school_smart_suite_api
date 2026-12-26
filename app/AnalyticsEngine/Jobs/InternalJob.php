<?php

namespace App\AnalyticsEngine\Jobs;

/** Marks jobs of the analytics engine itself, which are never recorded as job analytics. */
interface InternalJob {}
