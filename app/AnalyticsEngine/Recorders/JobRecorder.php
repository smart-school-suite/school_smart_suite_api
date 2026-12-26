<?php

namespace App\AnalyticsEngine\Recorders;

use App\AnalyticsEngine\AnalyticsManager;
use App\AnalyticsEngine\Context\AnalyticsContext;
use App\AnalyticsEngine\Context\ContextData;
use App\AnalyticsEngine\Enums\EventCategory;
use App\AnalyticsEngine\Jobs\InternalJob;
use App\AnalyticsEngine\Support\RecordingGuard;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\Queue;

/**
 * Follows every job from dispatch to its end, for all queue drivers.
 *
 * A small "analytics" entry in the job payload carries when it was queued and
 * for whom, so waiting time is known and everything recorded inside the job
 * belongs to the tenant and trace that started it.
 */
class JobRecorder
{
    /** @var array<int, array{id: string, started: int, wait: ?float, internal: bool}> running jobs, innermost last */
    private array $running = [];

    public function __construct(
        private readonly AnalyticsManager $analytics,
        private readonly AnalyticsContext $context,
        private readonly DatabaseRecorder $database,
        private readonly RecordingGuard $guard,
    ) {}

    public function register(Dispatcher $events): void
    {
        Queue::createPayloadUsing($this->payload(...));

        $events->listen(JobQueued::class, $this->queued(...));
        $events->listen(JobProcessing::class, $this->started(...));
        $events->listen(JobProcessed::class, $this->processed(...));
        $events->listen(JobReleasedAfterException::class, fn ($event) => $this->finished($event->job, 'job.retried'));
        $events->listen(JobFailed::class, fn (JobFailed $event) => $this->finished($event->job, 'job.failed', $event->exception));
        // The worker is killed right after this event: send now or never.
        $events->listen(JobTimedOut::class, function (JobTimedOut $event) {
            $this->finished($event->job, 'job.timed_out');
            $this->analytics->flush();
        });
        $events->listen([Looping::class, WorkerStopping::class], fn () => $this->analytics->flush());
    }

    public function payload(string $connection, ?string $queue, array $payload): array
    {
        $job = $payload['data']['command'] ?? null;
        if (! $this->analytics->enabled() || $job instanceof InternalJob) {
            return [];
        }
        $delay = is_object($job) ? ($job->delay ?? null) : null;
        $now = microtime(true);

        return ['analytics' => [
            'queued_at' => $now,
            // An intended delay is not waiting time.
            'due_at' => $now + match (true) {
                is_int($delay) => max(0, $delay),
                $delay instanceof \DateTimeInterface => max(0, $delay->getTimestamp() - $now),
                default => 0,
            },
            'context' => $this->context->current()->toArray(),
        ]];
    }

    public function queued(JobQueued $event): void
    {
        if ($event->job instanceof InternalJob || ! $this->analytics->enabled()) {
            return;
        }
        $payload = $event->payload();
        $class = $payload['displayName'] ?? 'unknown';
        if (! $this->ignored($class)) {
            $this->analytics->record('job.dispatched', [
                'job' => $class,
                'job_id' => $payload['uuid'] ?? '',
                'queue' => $event->queue ?? (string) config("queue.connections.{$event->connectionName}.queue", 'default'),
                'connection' => $event->connectionName,
            ], category: EventCategory::Job);
        }
        if ($event->job instanceof SendQueuedNotifications && config('analytics.notifications.enabled')) {
            foreach ((array) ($event->job->channels ?? []) as $channel) {
                app(NotificationRecorder::class)->record('notification.queued', (string) $channel, $event->job->notification::class, $event->job->notification->id);
            }
        }
    }

    public function started(JobProcessing $event): void
    {
        $payload = $event->job->payload();
        $class = $event->job->resolveName();
        $internal = is_subclass_of($payload['data']['commandName'] ?? '', InternalJob::class);
        $meta = $payload['analytics'] ?? [];
        // A release with a delay is not waiting time either, so only the first attempt has one.
        $wait = isset($meta['due_at']) && $event->job->attempts() <= 1 ? max(0.0, (microtime(true) - $meta['due_at']) * 1000) : null;

        $this->running[] = ['id' => (string) $event->job->uuid(), 'started' => hrtime(true), 'wait' => $wait, 'internal' => $internal];
        if ($internal) {
            $this->guard->pause();

            return;
        }
        if (count($this->running) === 1 && app()->runningInConsole()) {
            $this->database->discard(); // Queries of the worker itself, between jobs.
        }
        $this->context->enterJob($class, ContextData::fromArray($meta['context'] ?? [])->with(['source' => 'laravel-worker']));
        if (! $this->ignored($class)) {
            $this->analytics->record('job.started', $this->describe($event->job) + ['wait_ms' => $wait === null ? null : round($wait, 1)], category: EventCategory::Job);
        }
    }

    public function processed(JobProcessed $event): void
    {
        // Also raised when the job called fail() (JobFailed told us) or release().
        if (! $event->job->hasFailed()) {
            $this->finished($event->job, $event->job->isReleased() ? 'job.retried' : 'job.completed');
        }
    }

    private function finished(Job $job, string $name, ?\Throwable $exception = null): void
    {
        $run = end($this->running);
        if ($run === false || $run['id'] !== (string) $job->uuid()) {
            // Failed outside processing (too many attempts, queue:retry...): no duration.
            if ($name === 'job.failed' && ! is_subclass_of($job->payload()['data']['commandName'] ?? '', InternalJob::class) && ! $this->ignored($job->resolveName())) {
                $context = ContextData::fromArray($job->payload()['analytics']['context'] ?? [])->with(['source' => 'laravel-worker']);
                $this->analytics->record($name, $this->describe($job) + ['exception' => $exception ? $exception::class : ''], $context->toArray(), EventCategory::Job);
            }

            return;
        }
        array_pop($this->running);
        if ($run['internal']) {
            $this->guard->resume();

            return;
        }

        $class = $job->resolveName();
        if (! $this->ignored($class)) {
            $this->analytics->record($name, $this->describe($job) + [
                'duration_ms' => round((hrtime(true) - $run['started']) / 1e6, 3),
                'exception' => $exception ? $exception::class : '',
            ], category: EventCategory::Job);
        }
        // Inside a request (sync driver) the queries stay with the request.
        if ($this->running === [] && app()->runningInConsole()) {
            $this->database->report($class);
        }
        $this->context->leaveJob();
    }

    private function describe(Job $job): array
    {
        return [
            'job' => $job->resolveName(),
            'job_id' => (string) $job->uuid(),
            'queue' => (string) $job->getQueue(),
            'connection' => (string) $job->getConnectionName(),
            'attempt' => (int) $job->attempts(),
        ];
    }

    private function ignored(string $class): bool
    {
        return in_array($class, config('analytics.jobs.ignore', []), true);
    }
}
