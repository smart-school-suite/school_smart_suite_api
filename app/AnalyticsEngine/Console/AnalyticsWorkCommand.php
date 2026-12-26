<?php

namespace App\AnalyticsEngine\Console;

use App\AnalyticsEngine\Buffer\BatchOutcome;
use App\AnalyticsEngine\Buffer\BatchProcessor;
use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Support\RecordingGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Moves buffered events to ClickHouse until told to stop. Any number may run,
 * on any number of servers: each batch is claimed by one of them.
 */
class AnalyticsWorkCommand extends Command
{
    protected $signature = 'analytics:work
        {--dataset=* : Only these datasets (default: all)}
        {--sleep=500 : Milliseconds to wait when nothing is due}
        {--max-time=3600 : Seconds after which the worker exits, to be restarted (0: never)}
        {--memory=256 : Megabytes after which the worker exits}';

    protected $description = 'Send buffered analytics to ClickHouse, continuously';

    private bool $stop = false;

    public function handle(BatchProcessor $processor, RecordingGuard $guard): int
    {
        if (! config('analytics.enabled')) {
            $this->warn('Analytics is disabled (ANALYTICS_ENABLED=false).');

            return self::SUCCESS;
        }
        $datasets = $this->datasets();
        if ($datasets === null) {
            return self::INVALID;
        }

        $this->trap([SIGTERM, SIGINT, SIGQUIT], function () {
            $this->stop = true; // The current batch is finished first.
        });

        return $guard->silently(function () use ($processor, $datasets) {
            $started = time();
            $failures = 0;

            while (! $this->stop) {
                $busy = false;
                $failed = false;
                foreach ($datasets as $dataset) {
                    try {
                        $outcome = $processor->process($dataset);
                    } catch (Throwable $e) {
                        // Redis itself failed: nothing was lost, the lease will expire.
                        Log::warning('The analytics worker could not process a batch.', ['dataset' => $dataset->value, 'error' => class_basename($e) . ': ' . mb_substr($e->getMessage(), 0, 300)]);
                        $failed = true;
                        break;
                    }
                    if ($outcome === BatchOutcome::StoreUnavailable) {
                        $failed = true;
                        break;
                    }
                    $busy = $busy || $outcome !== BatchOutcome::Idle;
                }

                $failures = $failed ? $failures + 1 : 0;
                if ($failed) {
                    // One worker, one probe: claiming more batches would only park them.
                    $this->rest(min($processor->delay($failures), 60));
                } elseif (! $busy) {
                    $this->rest(max(10, (int) $this->option('sleep')) / 1000);
                }

                if (((int) $this->option('max-time') > 0 && time() - $started >= (int) $this->option('max-time'))
                    || memory_get_usage(true) / 1048576 >= (int) $this->option('memory')) {
                    break;
                }
            }

            return self::SUCCESS;
        });
    }

    /** @return Dataset[]|null */
    private function datasets(): ?array
    {
        if ($this->option('dataset') === []) {
            return Dataset::cases();
        }
        $datasets = array_map(static fn ($name) => Dataset::tryFrom($name), $this->option('dataset'));
        if (in_array(null, $datasets, true)) {
            $this->error('Unknown dataset. Use: ' . implode(', ', array_column(Dataset::cases(), 'value')));

            return null;
        }

        return $datasets;
    }

    /** Sleeps in short steps, so a stop signal is answered at once. */
    private function rest(float $seconds): void
    {
        $until = microtime(true) + $seconds;
        while (! $this->stop && ($left = $until - microtime(true)) > 0) {
            usleep((int) (min($left, 0.25) * 1e6));
        }
    }
}
