<?php

namespace App\AnalyticsEngine\Buffer;

use App\AnalyticsEngine\Context\TenantDirectory;
use App\AnalyticsEngine\Contracts\EventBuffer;
use App\AnalyticsEngine\Events\AnalyticsEvent;
use App\AnalyticsEngine\Reliability\LossLedger;
use App\AnalyticsEngine\Reliability\Outbox;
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
        private readonly Outbox $outbox,
        private readonly LossLedger $losses,
    ) {}

    /**
     * For ordinary events: never throws. What the buffer cannot take goes to the
     * outbox, except for the sheddable datasets (requests, metrics): those are
     * too many for the database and are entered in the loss ledger.
     *
     * @param AnalyticsEvent[] $events
     * @return bool whether the buffer took them
     */
    public function ingestQuietly(array $events): bool
    {
        if ($events === []) {
            return true;
        }
        if ($this->breaker->open()) {
            $this->guard->silently(fn () => $this->keep($events));

            return false;
        }
        $chunks = array_chunk($events, max(1, (int) config('analytics.collector.chunk')));
        foreach ($chunks as $i => $chunk) {
            try {
                $statuses = $this->ingest($chunk);
            } catch (Throwable $e) {
                $this->breaker->trip();
                Log::warning('Analytics events could not be buffered.', [
                    'events' => count($events),
                    'error' => class_basename($e) . ': ' . mb_substr($e->getMessage(), 0, 300),
                ]);
                // Whether Redis took this chunk before failing is unknown. Sending
                // it again is safe: both the buffer and the worker know event ids.
                $this->guard->silently(fn () => $this->keep(array_merge(...array_slice($chunks, $i))));

                return false;
            }
            $refused = array_intersect_key($chunk, array_flip(array_keys($statuses, AppendStatus::Refused, true)));
            if ($refused !== []) {
                $this->guard->silently(fn () => $this->keep($refused, LossLedger::SHED));
            }
        }

        return true;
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
            $this->breaker->reset();

            return $statuses;
        });
    }

    /** @param AnalyticsEvent[] $events */
    private function keep(array $events, string $reason = LossLedger::REDIS_UNAVAILABLE): void
    {
        $important = array_filter($events, static fn (AnalyticsEvent $event) => $event->critical || ! $event->dataset()->sheddable());
        $lost = array_diff_key($events, $important);
        if ($important !== [] && ! $this->outbox->rescue($important)) {
            $lost += $important;
        }
        if ($lost !== []) {
            $this->losses->add($lost, $reason);
        }
    }
}
