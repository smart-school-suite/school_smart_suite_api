<?php

namespace App\AnalyticsEngine\Console;

use App\AnalyticsEngine\Contracts\EventBuffer;
use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Storage\SchemaInstaller;
use App\AnalyticsEngine\Support\RecordingGuard;
use Illuminate\Console\Command;
use Throwable;

class AnalyticsStatusCommand extends Command
{
    protected $signature = 'analytics:status';

    protected $description = 'Show the analytics buffers, dead letters and ClickHouse state';

    public function handle(EventBuffer $buffer, SchemaInstaller $installer, RecordingGuard $guard): int
    {
        $this->line('Analytics: ' . (config('analytics.enabled') ? 'enabled' : 'disabled') . ', driver ' . config('analytics.driver'));

        return $guard->silently(function () use ($buffer, $installer) {
            $healthy = true;
            try {
                $rows = [];
                $errors = [];
                foreach (Dataset::cases() as $dataset) {
                    $stats = $buffer->stats($dataset);
                    $oldest = $stats['oldest_at'] ?? null;
                    $rows[] = [
                        $dataset->value, $stats['length'], $stats['batches'], $oldest ? round(microtime(true) - $oldest) . 's' : '-',
                        $stats['dead'], $stats['stored_total'] ?? 0, $stats['shed_total'] ?? 0, $stats['duplicates_total'] ?? 0,
                    ];
                    if ($stats['last_error'] ?? null) {
                        $errors[] = "{$dataset->value}: {$stats['last_error']}";
                    }
                }
                $this->table(['Dataset', 'Waiting', 'Open batches', 'Oldest', 'Dead letters', 'Stored', 'Shed', 'Duplicates'], $rows);
                foreach ($errors as $error) {
                    $this->warn($error);
                }
            } catch (Throwable $e) {
                $this->error('Buffer: ' . class_basename($e) . ': ' . $e->getMessage());
                $healthy = false;
            }

            try {
                $pending = $installer->pending();
                $pending === [] ? $this->info('ClickHouse: connected, schema up to date')
                    : $this->warn('ClickHouse: connected, schema not installed: ' . implode(', ', $pending) . ' (run analytics:clickhouse-install)');
                $healthy = $healthy && $pending === [];
            } catch (Throwable $e) {
                $this->error('ClickHouse: ' . $e->getMessage());
                $healthy = false;
            }

            return $healthy ? self::SUCCESS : self::FAILURE;
        });
    }
}
