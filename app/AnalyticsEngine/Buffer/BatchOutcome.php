<?php

namespace App\AnalyticsEngine\Buffer;

enum BatchOutcome
{
    case Idle;
    case Stored;
    case StoreUnavailable;
    case Rejected;
    case DeadLettered;
}
