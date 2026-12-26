<?php

namespace App\AnalyticsEngine\Buffer;

use App\AnalyticsEngine\Events\AnalyticsEvent;
use Illuminate\Support\Facades\Log;

/**
 * Holds the events of the current request or job in memory and sends them
 * together: after the response in a request, between jobs in a worker. This is
 * why tracking an event costs a request no network call.
 */
class EventCollector
{
    /** @var AnalyticsEvent[] */
    private array $events = [];
    private int $dropped = 0;

    public function __construct(private readonly EventIngestor $ingestor) {}

    public function add(AnalyticsEvent $event): void
    {
        // A long job may wait for the network; a request may not, so there the
        // excess is dropped instead.
        if (app()->runningInConsole() && count($this->events) >= config('analytics.collector.chunk')) {
            $this->flush();
        }
        if (count($this->events) >= config('analytics.collector.max_events')) {
            $this->dropped++;

            return;
        }
        $this->events[] = $event;
    }

    public function flush(): void
    {
        $events = $this->events;
        $this->events = [];
        if ($this->dropped > 0) {
            Log::warning('Analytics events dropped: too many in one request or job.', ['dropped' => $this->dropped]);
            $this->dropped = 0;
        }
        $this->ingestor->ingestQuietly($events);
    }

    /** @return AnalyticsEvent[] */
    public function pending(): array
    {
        return $this->events;
    }
}
