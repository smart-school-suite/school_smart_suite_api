<?php

namespace App\Providers;

use App\AnalyticsEngine\AnalyticsManager;
use App\AnalyticsEngine\Buffer\EventCollector;
use App\AnalyticsEngine\Buffer\InMemoryEventBuffer;
use App\AnalyticsEngine\Buffer\NullEventBuffer;
use App\AnalyticsEngine\Buffer\RedisEventBuffer;
use App\AnalyticsEngine\Console;
use App\AnalyticsEngine\Context\AnalyticsContext;
use App\AnalyticsEngine\Context\TenantDirectory;
use App\AnalyticsEngine\Contracts\AnalyticsStore;
use App\AnalyticsEngine\Contracts\EventBuffer;
use App\AnalyticsEngine\Instrumentation;
use App\AnalyticsEngine\Recorders\DatabaseRecorder;
use App\AnalyticsEngine\Recorders\JobRecorder;
use App\AnalyticsEngine\Storage\ClickHouseConnection;
use App\AnalyticsEngine\Storage\ClickHouseStore;
use App\AnalyticsEngine\Support\AnalyticsRedis;
use App\AnalyticsEngine\Support\CircuitBreaker;
use App\AnalyticsEngine\Support\RecordingGuard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

/** The analytics engine (app/AnalyticsEngine, docs/analytics.md). */
class AnalyticsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Singletons hold the state of the running request or job.
        foreach ([
            RecordingGuard::class, AnalyticsRedis::class, AnalyticsContext::class, TenantDirectory::class, EventCollector::class,
            AnalyticsManager::class, DatabaseRecorder::class, JobRecorder::class, Instrumentation::class,
        ] as $class) {
            $this->app->singleton($class);
        }
        $this->app->singleton(CircuitBreaker::class, fn () => new CircuitBreaker(storage_path('framework/cache/analytics-redis-down')));
        $this->app->singleton(EventBuffer::class, fn ($app) => $app->make(match (config('analytics.driver')) {
            'redis' => RedisEventBuffer::class,
            'memory' => InMemoryEventBuffer::class,
            'null' => NullEventBuffer::class,
            default => throw new InvalidArgumentException('Unknown ANALYTICS_DRIVER [' . config('analytics.driver') . ']: use redis, memory or null.'),
        }));
        $this->app->bind(AnalyticsStore::class, ClickHouseStore::class);

        // The installed ClickHouse package, with the timeouts it does not configure itself.
        $this->callAfterResolving('db', fn ($db) => $db->extend('clickhouse', ClickHouseConnection::make(...)));
    }

    public function boot(): void
    {
        RateLimiter::for('analytics-ingest', fn (Request $request) => Limit::perMinute((int) config('analytics.ingest.rate_per_minute'))->by('analytics-ingest:' . $request->ip()));
        RateLimiter::for('analytics-read', fn (Request $request) => Limit::perMinute((int) config('analytics.query.rate_per_minute'))
            ->by('analytics-read:' . ($request->user() ? class_basename($request->user()) . ':' . $request->user()->getKey() : $request->ip())));

        if ($this->app->runningInConsole()) {
            $this->commands([
                Console\AnalyticsWorkCommand::class,
                Console\AnalyticsFlushCommand::class,
                Console\AnalyticsPublishCommand::class,
                Console\AnalyticsSampleCommand::class,
                Console\AnalyticsStatusCommand::class,
                Console\AnalyticsDeadLettersCommand::class,
                Console\AnalyticsClickHouseInstallCommand::class,
            ]);
        }

        if (! config('analytics.enabled')) {
            return;
        }
        $this->app->make(Instrumentation::class)->register();
        if (config('analytics.system.enabled')) {
            $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule
                ->command('analytics:sample')->everyMinute()->withoutOverlapping(5)->onOneServer());
        }
    }
}
