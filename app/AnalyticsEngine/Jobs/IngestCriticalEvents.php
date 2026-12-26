<?php

namespace App\AnalyticsEngine\Jobs;

use App\AnalyticsEngine\Buffer\AppendStatus;
use App\AnalyticsEngine\Buffer\EventIngestor;
use App\AnalyticsEngine\Events\AnalyticsEvent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;

/**
 * The durable path of critical events. The job waits in the application's queue
 * (MySQL today) until Redis takes the events.
 *
 * Repeating it is safe: the buffer knows the event ids it already has.
 */
class IngestCriticalEvents implements InternalJob, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 30;

    /** @param array<int, array> $events in the wire format */
    public function __construct(public readonly array $events)
    {
        $this->onConnection(config('analytics.queue.connection'));
        $this->onQueue(config('analytics.queue.name'));
    }

    /** About a day in total, then failed_jobs keeps the events: queue:retry brings them back. */
    public function tries(): int
    {
        return 30;
    }

    public function backoff(): array
    {
        return [10, 30, 60, 300, 900, 1800, 3600];
    }

    public function handle(EventIngestor $ingestor): void
    {
        $statuses = $ingestor->ingest(array_map(
            static fn (array $event) => AnalyticsEvent::fromArray($event, critical: true, redeliverable: true),
            $this->events,
        ));

        if (in_array(AppendStatus::Refused, $statuses, true)) {
            throw new RuntimeException('The analytics buffer is full; critical events are waiting.');
        }
    }
}
