<?php

namespace App\AnalyticsEngine\Buffer;

use App\AnalyticsEngine\Context\TenantDirectory;
use App\AnalyticsEngine\Contracts\EventBuffer;
use App\AnalyticsEngine\Events\AnalyticsEvent;
use App\AnalyticsEngine\Support\CircuitBreaker;
use App\AnalyticsEngine\Support\RecordingGuard;
use Illuminate\Support\Facades\Log;
use Throwable;

/** The one way into the buffer: completes the tenant, appends, and contains failures. */
class EventIngestor
{
    public function __construct(
        private readonly EventBuffer $buffer,
        private readonly TenantDirectory $tenants,
        private readonly CircuitBreaker $breaker,
        private readonly RecordingGuard $guard,
    ) {}

    /**
     * For ordinary events: never throws. If the buffer is unreachable they are
     * lost, which is logged once per outage window.
     *
     * @param AnalyticsEvent[] $events
     */
    public function ingestQuietly(array $events): bool
    {
        if ($events === [] || $this->breaker->open()) {
            return false;
        }
        try {
            $this->ingest($events);

            return true;
        } catch (Throwable $e) {
            $this->breaker->trip();
            Log::warning('Analytics events could not be buffered.', [
                'events' => count($events),
                'error' => class_basename($e) . ': ' . mb_substr($e->getMessage(), 0, 300),
            ]);

            return false;
        }
    }

    /**
     * For events that must arrive: throws when the buffer is unreachable, so the
     * caller can try again. Safe to repeat with the same event ids.
     *
     * @param AnalyticsEvent[] $events
     * @return AppendStatus[] with the keys of $events
     */
    public function ingest(array $events): array
    {
        return $this->guard->silently(function () use ($events) {
            $events = array_map(fn (AnalyticsEvent $event) => $event->tenantId === null && $event->schoolBranchId !== null
                ? $event->with(['tenantId' => $this->tenants->tenantOf($event->schoolBranchId)])
                : $event, $events);

            $statuses = [];
            foreach (array_chunk($events, max(1, (int) config('analytics.collector.chunk')), true) as $chunk) {
                $statuses += $this->buffer->append($chunk);
            }

            return $statuses;
        });
    }
}
