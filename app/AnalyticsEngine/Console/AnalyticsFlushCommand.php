<?php

namespace App\AnalyticsEngine\Console;

use App\AnalyticsEngine\Buffer\BatchOutcome;
use App\AnalyticsEngine\Buffer\BatchProcessor;
use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Reliability\Maintenance;
use App\AnalyticsEngine\Support\RecordingGuard;
use Illuminate\Console\Command;

/** Sends everything that waits now, without regard to batch sizes and intervals. */
class AnalyticsFlushCommand extends Command
{
    protected $signature = 'analytics:flush {dataset? : Only this dataset}';

    protected $description = 'Send all waiting analytics to ClickHouse once';

    public function handle(BatchProcessor $processor, RecordingGuard $guard, Maintenance $maintenance): int
    {
        $datasets = $this->argument('dataset') === null ? Dataset::cases() : array_filter([Dataset::tryFrom($this->argument('dataset'))]);
        if ($datasets === []) {
            $this->error('Unknown dataset. Use: ' . implode(', ', array_column(Dataset::cases(), 'value')));

            return self::INVALID;
        }

        return $guard->silently(function () use ($processor, $datasets, $maintenance) {
            $maintenance->tick(all: true);
            $failed = false;
            foreach ($datasets as $dataset) {
                $batches = 0;
                while (($outcome = $processor->process($dataset, force: true)) !== BatchOutcome::Idle) {
                    if ($outcome === BatchOutcome::StoreUnavailable) {
                        $this->error('ClickHouse is unavailable; the events stay in the buffer. See analytics:status.');

                        return self::FAILURE;
                    }
                    if ($outcome === BatchOutcome::TableUnavailable) {
                        $failed = true;
                        break;
                    }
                    $failed = $failed || $outcome !== BatchOutcome::Stored;
                    $batches += (int) ($outcome === BatchOutcome::Stored);
                }
                $this->line("{$dataset->value}: {$batches} batch(es) stored");
            }
            if ($failed) {
                $this->warn('Some batches were refused. See analytics:status.');
            }

            return $failed ? self::FAILURE : self::SUCCESS;
        });
    }
}
