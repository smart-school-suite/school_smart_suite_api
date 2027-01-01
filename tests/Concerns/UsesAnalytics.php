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
use App\AnalyticsEngine\Reliability\LossLedger;
use App\AnalyticsEngine\Reliability\Maintenance;
use App\AnalyticsEngine\Reliability\Outbox;
use App\AnalyticsEngine\Support\CircuitBreaker;
use App\AnalyticsEngine\Support\ClickHouseBreaker;
use App\Providers\AnalyticsServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Queue;
use Illuminate\Support\Facades\Schema;

/** Connects and switches on the analytics engine inside a test; the application does not load it. */
trait UsesAnalytics
{
    /** Runs once the test database is there (Laravel calls setUp{Trait}). */
    protected function setUpUsesAnalytics(): void
    {
        $this->app->register(AnalyticsServiceProvider::class);
        if (isset(class_uses_recursive(static::class)[RefreshDatabase::class]) && ! Schema::hasTable('analytics_outbox')) {
            (require database_path('analytics/2027_01_01_090000_create_analytics_outbox_table.php'))->up();
        }
    }

    protected function enableAnalytics(array $config = [], bool $instrument = true): void
    {
        config(['analytics.enabled' => true, 'analytics.driver' => 'memory', ...$config]);
        foreach ([EventBuffer::class, EventIngestor::class, EventCollector::class, AnalyticsManager::class, AnalyticsContext::class, TenantDirectory::class, Instrumentation::class] as $class) {
            $this->app->forgetInstance($class);
        }
        \App\AnalyticsEngine\Facades\Analytics::clearResolvedInstances();
        // State files of this test alone.
        $file = tempnam(sys_get_temp_dir(), 'analytics-test');
        unlink($file);
        $this->app->instance(CircuitBreaker::class, new CircuitBreaker("{$file}-redis"));
        $this->app->instance(ClickHouseBreaker::class, new ClickHouseBreaker("{$file}-clickhouse"));
        foreach ([LossLedger::class => '$file', Outbox::class => '$sizeFile', Maintenance::class => '$stateFile'] as $class => $argument) {
            $this->app->when($class)->needs($argument)->give("{$file}-" . class_basename($class));
        }
        if ($instrument) {
            $this->app->make(Instrumentation::class)->register();
        }
        $this->beforeApplicationDestroyed(function () use ($file) {
            array_map('unlink', glob("{$file}-*") ?: []);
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
