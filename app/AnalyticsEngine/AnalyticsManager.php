<?php

namespace App\AnalyticsEngine;

use App\AnalyticsEngine\Buffer\EventCollector;
use App\AnalyticsEngine\Context\AnalyticsContext;
use App\AnalyticsEngine\Enums\EventCategory;
use App\AnalyticsEngine\Events\AnalyticsEvent;
use App\AnalyticsEngine\Events\EventFactory;
use App\AnalyticsEngine\Events\InvalidAnalyticsEvent;
use App\AnalyticsEngine\Jobs\IngestCriticalEvents;
use App\AnalyticsEngine\Reliability\Outbox;
use App\AnalyticsEngine\Support\RecordingGuard;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What application code uses, through the Analytics facade.
 *
 * No method here throws, waits for the network or returns a result: analytics
 * may fail, the business operation may not. Mistakes in an event are logged.
 */
class AnalyticsManager
{
    public function __construct(
        private readonly EventFactory $factory,
        private readonly EventCollector $collector,
        private readonly AnalyticsContext $context,
        private readonly RecordingGuard $guard,
        private readonly Outbox $outbox,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('analytics.enabled') && $this->guard->recording();
    }

    /**
     * Records a business event.
     *
     * Called inside a database transaction, the event is recorded once it
     * commits, and not at all if it is rolled back.
     *
     * @param string $name "module.what_happened", see config analytics.events.categories
     * @param array $properties ids, counts and flags; no personal data
     * @param array $context overrides of ContextData fields, e.g. AnalyticsContext::forUser($user)
     * @param string|null $eventId a UUID of your own, when the same event may be recorded twice
     */
    public function track(string $name, array $properties = [], array $context = [], int $version = 1, ?string $eventId = null, ?DateTimeInterface $occurredAt = null): void
    {
        $this->attempt($name, function () use ($name, $properties, $context, $version, $eventId, $occurredAt) {
            $event = $this->make($name, $properties, $context, null, $version, $eventId, $occurredAt);
            DB::afterCommit(fn () => $this->collector->add($event));
        });
    }

    /**
     * Records several events: a list of [name, properties, context].
     *
     * @param array<array{0: string, 1?: array, 2?: array}> $events
     */
    public function trackMany(array $events): void
    {
        foreach ($events as $event) {
            $this->track($event[0], $event[1] ?? [], $event[2] ?? []);
        }
    }

    /**
     * Records an event that must not be lost. It is written to the outbox table
     * at once: call this inside the transaction of the business change, and the
     * two are committed or rolled back together. The worker delivers it and
     * keeps the row until ClickHouse has the event.
     *
     * Costs one insert, so keep it for events that matter. Should the outbox
     * fail, a queued job takes its place after the commit.
     *
     * The one exception to "never throws": an error that ended the surrounding
     * transaction (deadlock, lost connection) is passed on, because the business
     * change is gone too.
     *
     * @throws QueryException
     */
    public function critical(string $name, array $properties = [], array $context = [], int $version = 1, ?string $eventId = null): void
    {
        $event = null;
        $this->attempt($name, function () use (&$event, $name, $properties, $context, $version, $eventId) {
            $event = $this->make($name, $properties, $context, null, $version, $eventId, critical: true);
        });
        if ($event === null) {
            return;
        }

        if ($this->outbox->enabled()) {
            try {
                $this->guard->silently(fn () => $this->outbox->write([$event]));

                return;
            } catch (Throwable $e) {
                if ($e instanceof QueryException && DB::transactionLevel() > 0 && $this->endedTransaction($e)) {
                    throw $e;
                }
                Log::warning('A critical analytics event could not be written to the outbox.', ['event' => $event->eventName, 'event_id' => $event->eventId, 'error' => class_basename($e)]);
            }
        }
        $this->attempt($name, fn () => DB::afterCommit(function () use ($event) {
            try {
                dispatch(new IngestCriticalEvents([$event->toArray()]));
            } catch (Throwable $e) {
                // The queue is down; the ordinary path may still work.
                Log::warning('A critical analytics event could not be queued.', ['event' => $event->eventName, 'event_id' => $event->eventId, 'error' => class_basename($e)]);
                $this->collector->add($event);
            }
        }));
    }

    /** Adds to a counter metric, e.g. increment('import.rows', 250, ['type' => 'student']). */
    public function increment(string $metric, int|float $by = 1, array $labels = []): void
    {
        $this->recordMetric($metric, $by, 'counter', 'count', $labels);
    }

    /** Records the current value of something, e.g. a queue length. */
    public function gauge(string $metric, int|float $value, array $labels = [], string $unit = ''): void
    {
        $this->recordMetric($metric, $value, 'gauge', $unit, $labels);
    }

    public function timing(string $metric, float $milliseconds, array $labels = []): void
    {
        $this->recordMetric($metric, $milliseconds, 'timing', 'ms', $labels);
    }

    /** @param string $kind counter, gauge or timing. @param array $labels few distinct values only: never ids of people or records */
    public function recordMetric(string $metric, int|float $value, string $kind = 'gauge', string $unit = '', array $labels = []): void
    {
        $this->attempt($metric, function () use ($metric, $value, $kind, $unit, $labels) {
            if (! in_array($kind, ['counter', 'gauge', 'timing'], true) || ! is_finite((float) $value)) {
                throw new InvalidAnalyticsEvent("Invalid value or kind for metric [{$metric}].");
            }
            $this->collector->add($this->make($metric, compact('kind', 'value', 'unit', 'labels'), [], EventCategory::System));
        });
    }

    /** Records an exception: its class and place, not its trace. Sentry keeps the details. */
    public function exception(Throwable $e, array $context = []): void
    {
        $this->attempt('error.reported', function () use ($e, $context) {
            $file = str_starts_with($e->getFile(), base_path()) ? ltrim(substr($e->getFile(), strlen(base_path())), '/\\') : basename($e->getFile());
            $this->record('error.reported', [
                'exception' => str_contains($e::class, '@anonymous') ? 'anonymous' : $e::class,
                'code' => mb_substr((string) $e->getCode(), 0, 32),
                'location' => "{$file}:{$e->getLine()}",
                'fingerprint' => sha1($e::class . '|' . $file . '|' . $e->getLine()),
                'origin' => $this->origin(),
                // Database messages quote the values of the query.
                'message' => config('analytics.errors.capture_message') && ! $e instanceof \PDOException ? $e->getMessage() : '',
            ], $context, EventCategory::Error);
        });
    }

    /**
     * Records one HTTP request. RecordHttpRequest calls this for every request of
     * the application; call it yourself only for traffic that does not pass there.
     *
     * @param string $route the route template, e.g. "/api/v1/students/{studentId}"
     */
    public function recordHttpRequest(string $method, string $route, int $status, float $durationMs, int $requestBytes = 0, int $responseBytes = 0, array $context = [], ?DateTimeInterface $occurredAt = null): void
    {
        $this->attempt('http.request', fn () => $this->collector->add($this->make('http.request', [
            'method' => strtoupper($method),
            'route' => $route,
            'status' => $status,
            'duration_ms' => round($durationMs, 3),
            'request_bytes' => max(0, $requestBytes),
            'response_bytes' => max(0, $responseBytes),
        ], $context, EventCategory::Http, occurredAt: $occurredAt)));
    }

    /** For the engine's own recorders: a technical event of a fixed category, regardless of transactions. */
    public function record(string $name, array $properties, array $context = [], ?EventCategory $category = null, ?DateTimeInterface $occurredAt = null): void
    {
        $this->attempt($name, fn () => $this->collector->add($this->make($name, $properties, $context, $category, occurredAt: $occurredAt)));
    }

    /** Sends what was collected now instead of at the end of the request or job. */
    public function flush(): void
    {
        try {
            $this->collector->flush();
        } catch (Throwable $e) {
            Log::warning('Analytics could not be flushed.', ['error' => class_basename($e) . ': ' . $e->getMessage()]);
        }
    }

    /** What is running: "GET /api/v1/...", a job class, or "console". */
    public function origin(): string
    {
        if (($job = $this->context->currentJob()) !== null) {
            return $job;
        }
        $request = app()->bound('request') ? app('request') : null;
        $route = $request?->route();

        return $route instanceof \Illuminate\Routing\Route ? $request->method() . ' /' . ltrim($route->uri(), '/') : (app()->runningInConsole() ? 'console' : 'unmatched');
    }

    private function make(string $name, array $properties, array $context, ?EventCategory $category = null, int $version = 1, ?string $eventId = null, ?DateTimeInterface $occurredAt = null, bool $critical = false): AnalyticsEvent
    {
        $current = $this->context->current();

        return $this->factory->make($name, $properties, $context === [] ? $current : $current->with($context), $category, $version, $eventId, $occurredAt, $critical);
    }

    private function attempt(string $name, callable $record): void
    {
        if (! $this->enabled()) {
            return;
        }
        try {
            $record();
        } catch (Throwable $e) {
            Log::warning('An analytics event was not recorded.', ['event' => mb_substr(mb_scrub($name), 0, 100), 'error' => class_basename($e) . ': ' . mb_substr($e->getMessage(), 0, 300)]);
        }
    }

    private function endedTransaction(QueryException $e): bool
    {
        return in_array((string) $e->getCode(), ['40001', '40P01'], true) || in_array((int) ($e->errorInfo[1] ?? 0), [1213, 2006, 2013], true);
    }
}
