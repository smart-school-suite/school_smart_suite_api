<?php

namespace App\AnalyticsEngine\Buffer;

/** What happened to an appended event. Values match Buffer/lua/append.lua. */
enum AppendStatus: int
{
    case Stored = 1;
    case Duplicate = 2;
    /** Counted live, not stored: the buffer is nearly full. */
    case Shed = 3;
    /** A critical event found the buffer full. Nothing changed; try again. */
    case Refused = 4;
}
