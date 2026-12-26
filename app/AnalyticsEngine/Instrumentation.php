<?php

namespace App\AnalyticsEngine;

use App\AnalyticsEngine\Http\RecordHttpRequest;
use App\AnalyticsEngine\Recorders\BusinessEventRecorder;
use App\AnalyticsEngine\Recorders\DatabaseRecorder;
use App\AnalyticsEngine\Recorders\JobRecorder;
use App\AnalyticsEngine\Recorders\NotificationRecorder;
use App\AnalyticsEngine\Recorders\RecordingPushGateway;
use App\Services\Push\PushGateway;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Exceptions\Handler;
use Throwable;

/**
 * Connects the engine to the application: middleware, event listeners and the
 * exception handler. Runs at boot, and only when analytics is enabled.
 */
class Instrumentation
{
    private bool $registered = false;

    public function __construct(private readonly Application $app) {}

    public function register(): void
    {
        if ($this->registered) {
            return;
        }
        $this->registered = true;
        $events = $this->app->make('events');

        if (config('analytics.http.enabled')) {
            // First in line, so the time of every other middleware is included.
            $this->app->make(Kernel::class)->prependMiddleware(RecordHttpRequest::class);
        }
        if (config('analytics.database.enabled')) {
            $this->app->make(DatabaseRecorder::class)->register($events);
        }
        if (config('analytics.jobs.enabled')) {
            $this->app->make(JobRecorder::class)->register($events);
        }
        if (config('analytics.notifications.enabled')) {
            $this->app->make(NotificationRecorder::class)->register($events);
            $this->app->extend(PushGateway::class, fn (PushGateway $gateway, $app) => new RecordingPushGateway($gateway, $app->make(NotificationRecorder::class)));
        }
        if (config('analytics.business_events.enabled')) {
            $this->app->make(BusinessEventRecorder::class)->register($events);
        }

        $this->reportErrors();

        // After the response was sent, or when a command ends. The end of a queued
        // job is covered by JobRecorder.
        $this->app->terminating(fn () => $this->app->make(AnalyticsManager::class)->flush());
    }

    private function reportErrors(): void
    {
        $register = function ($handler) {
            if (! $handler instanceof Handler) {
                return;
            }
            // After bootstrap/app.php's callbacks: expected 4xx answers never get here.
            $handler->reportable(function (Throwable $e) {
                try {
                    if (config('analytics.errors.enabled')) {
                        $this->app->make(AnalyticsManager::class)->exception($e);
                    }
                    if (config('analytics.database.enabled')) {
                        $this->app->make(DatabaseRecorder::class)->failure($e);
                    }
                } catch (Throwable) {
                    // Reporting an error must not raise another.
                }
            });
        };

        $this->app->afterResolving(ExceptionHandler::class, $register);
        if ($this->app->resolved(ExceptionHandler::class)) {
            $register($this->app->make(ExceptionHandler::class));
        }
    }
}
