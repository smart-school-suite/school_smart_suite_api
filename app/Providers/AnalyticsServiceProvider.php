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
use App\AnalyticsEngine\Reliability\LossLedger;
use App\AnalyticsEngine\Reliability\Maintenance;
use App\AnalyticsEngine\Reliability\Outbox;
use App\AnalyticsEngine\Storage\ClickHouseConnection;
use App\AnalyticsEngine\Storage\ClickHouseStore;
use App\AnalyticsEngine\Support\AnalyticsRedis;
use App\AnalyticsEngine\Support\CircuitBreaker;
use App\AnalyticsEngine\Support\ClickHouseBreaker;
use App\AnalyticsEngine\Support\RecordingGuard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

/**
 * The analytics engine (app/AnalyticsEngine, docs/analytics.md).
 *
 * Not in bootstrap/providers.php yet, so nothing of the engine is loaded. Adding
 * it there brings its routes, channels, migration, commands and schedule.
 */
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
        // Files of this server, for what must work while Redis does not.
        $file = static fn (string $name) => storage_path("framework/cache/analytics-{$name}");
        $this->app->singleton(CircuitBreaker::class, fn () => new CircuitBreaker($file('redis-down')));
        $this->app->singleton(ClickHouseBreaker::class, fn () => new ClickHouseBreaker($file('clickhouse-down')));
        $this->app->when(LossLedger::class)->needs('$file')->give(fn () => $file('losses'));
        $this->app->when(Outbox::class)->needs('$sizeFile')->give(fn () => $file('outbox-size'));
        $this->app->when(Maintenance::class)->needs('$stateFile')->give(fn () => $file('redis-server'));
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
        $this->loadMigrationsFrom(database_path('analytics'));
        if (! $this->app->routesAreCached()) {
            Route::prefix('api/v1/analytics')->group(base_path('routes/Analytics/Analytics.php'));
        }
        require base_path('routes/Analytics/channels.php');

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
                Console\AnalyticsHealthCommand::class,
                Console\AnalyticsReconcileCommand::class,
            ]);
        }

        if (! config('analytics.enabled')) {
            return;
        }
        $this->app->make(Instrumentation::class)->register();
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            if (config('analytics.health.alerts')) {
                $schedule->command('analytics:health --alert')->everyMinute()->withoutOverlapping(5)->onOneServer();
            }
            if (config('analytics.driver') === 'redis') {
                $schedule->command('analytics:reconcile')->hourlyAt(25)->withoutOverlapping(30)->onOneServer();
            }
        });
        if (config('analytics.system.enabled')) {
            $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule
                ->command('analytics:sample')->everyMinute()->withoutOverlapping(5)->onOneServer());
        }
    }
}
