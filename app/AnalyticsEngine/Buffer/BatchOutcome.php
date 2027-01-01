<?php

namespace App\AnalyticsEngine\Buffer;

enum BatchOutcome
{
    case Idle;
    case Stored;
    /** Nothing can be stored now. */
    case StoreUnavailable;
    /** Only this dataset cannot be stored: its table is not installed. */
    case TableUnavailable;
    case Rejected;
    case DeadLettered;
}
