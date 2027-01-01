<?php

namespace App\AnalyticsEngine\Buffer;

use App\AnalyticsEngine\Events\AnalyticsEvent;
use App\AnalyticsEngine\Reliability\LossLedger;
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
    /** @var AnalyticsEvent[] */
    private array $dropped = [];

    public function __construct(private readonly EventIngestor $ingestor, private readonly LossLedger $losses) {}

    public function add(AnalyticsEvent $event): void
    {
        // A long job may wait for the network; a request may not, so there the
        // excess is dropped instead: first requests and metrics, other events
        // only far beyond the limit.
        if (app()->runningInConsole() && count($this->events) >= config('analytics.collector.chunk')) {
            $this->flush();
        }
        $max = (int) config('analytics.collector.max_events');
        if (count($this->events) >= ($event->dataset()->sheddable() ? $max : $max * 10)) {
            $this->dropped[] = $event;

            return;
        }
        $this->events[] = $event;
    }

    public function flush(): void
    {
        $events = $this->events;
        $this->events = [];
        if ($this->dropped !== []) {
            Log::warning('Analytics events dropped: too many in one request or job.', ['dropped' => count($this->dropped)]);
            $this->losses->add($this->dropped, LossLedger::TOO_MANY_AT_ONCE);
            $this->dropped = [];
        }
        $this->ingestor->ingestQuietly($events);
    }

    /** @return AnalyticsEvent[] */
    public function pending(): array
    {
        return $this->events;
    }
}
