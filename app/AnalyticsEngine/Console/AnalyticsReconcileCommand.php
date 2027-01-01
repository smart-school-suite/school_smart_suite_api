<?php

namespace App\AnalyticsEngine\Console;

use App\AnalyticsEngine\Monitoring\Metrics;
use App\AnalyticsEngine\Query\TimeRange;
use App\AnalyticsEngine\Reliability\Reconciler;
use App\AnalyticsEngine\Support\RecordingGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class AnalyticsReconcileCommand extends Command
{
    protected $signature = 'analytics:reconcile
        {--hours=48 : Hours to look back}
        {--repair : Build hourly aggregates that do not agree again from the raw events}';

    protected $description = 'Compare live counters, raw events and hourly aggregates (scheduled hourly, without --repair)';

    public function handle(Reconciler $reconciler, Metrics $metrics, RecordingGuard $guard): int
    {
        return $guard->silently(function () use ($reconciler, $metrics) {
            try {
                $hours = max(1, (int) $this->option('hours'));
                $differences = $reconciler->check($hours);
                if ($this->option('repair')) {
                    foreach ($differences as $difference) {
                        if ($difference['check'] === 'hourly') {
                            $reconciler->repair($difference['dataset'], $difference['hour']);
                            $this->info("Rebuilt {$difference['dataset']} of " . TimeRange::iso($difference['hour']));
                        }
                    }
                    $differences = $reconciler->check($hours);
                }
            } catch (Throwable $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $metrics->set('reconciliation', json_encode(['at' => TimeRange::iso(time()), 'hours' => $hours, 'differences' => count($differences)]));
            if ($differences === []) {
                $this->info('Everything agrees.');

                return self::SUCCESS;
            }
            $this->table(['Check', 'Dataset', 'Hour', 'Expected', 'Found'], array_map(static fn ($d) => [$d['check'], $d['dataset'], TimeRange::iso($d['hour']), $d['expected'], $d['found']], $differences));
            Log::warning('Analytics numbers do not agree.', ['differences' => array_slice($differences, 0, 20)]);

            return self::FAILURE;
        });
    }
}
