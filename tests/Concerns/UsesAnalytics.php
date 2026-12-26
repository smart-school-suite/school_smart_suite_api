<?php

namespace Tests\Concerns;

use App\AnalyticsEngine\AnalyticsManager;
use App\AnalyticsEngine\Buffer\EventCollector;
use App\AnalyticsEngine\Buffer\EventIngestor;
use App\AnalyticsEngine\Buffer\InMemoryEventBuffer;
use App\AnalyticsEngine\Context\AnalyticsContext;
use App\AnalyticsEngine\Context\TenantDirectory;
use App\AnalyticsEngine\Contracts\EventBuffer;
use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Instrumentation;
use App\AnalyticsEngine\Support\CircuitBreaker;
use Illuminate\Queue\Queue;

/** Switches the analytics engine on inside a test; it is off by default. */
trait UsesAnalytics
{
    protected function enableAnalytics(array $config = [], bool $instrument = true): void
    {
        config(['analytics.enabled' => true, 'analytics.driver' => 'memory', ...$config]);
        foreach ([EventBuffer::class, EventIngestor::class, EventCollector::class, AnalyticsManager::class, AnalyticsContext::class, TenantDirectory::class, Instrumentation::class] as $class) {
            $this->app->forgetInstance($class);
        }
        \App\AnalyticsEngine\Facades\Analytics::clearResolvedInstances();
        $file = tempnam(sys_get_temp_dir(), 'analytics-breaker');
        unlink($file);
        $this->app->instance(CircuitBreaker::class, $breaker = new CircuitBreaker($file));
        if ($instrument) {
            $this->app->make(Instrumentation::class)->register();
        }
        $this->beforeApplicationDestroyed(function () use ($breaker) {
            $breaker->reset();
            Queue::createPayloadUsing(null); // Static: it would reach other tests.
        });
    }

    /** What has been recorded so far, in the wire format. */
    protected function recorded(?Dataset $dataset = null, ?string $name = null): array
    {
        app(AnalyticsManager::class)->flush();
        /** @var InMemoryEventBuffer $buffer */
        $buffer = app(EventBuffer::class);

        return array_values(array_filter($buffer->events($dataset), static fn ($event) => $name === null || $event['event_name'] === $name));
    }
}
