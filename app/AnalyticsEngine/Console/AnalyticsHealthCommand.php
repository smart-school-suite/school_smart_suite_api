<?php

namespace App\AnalyticsEngine\Console;

use App\AnalyticsEngine\Monitoring\HealthReport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class AnalyticsHealthCommand extends Command
{
    protected $signature = 'analytics:health
        {--json : Print everything as JSON}
        {--alert : Log checks that fail, when they begin to and once an hour after (scheduled every minute)}';

    protected $description = 'Check the analytics engine. Exit code: 0 ok, 1 warning, 2 critical';

    public function handle(HealthReport $health): int
    {
        $report = $health->collect();
        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->table(['Check', 'Status', 'Details'], array_map('array_values', $report['checks']));
        }
        if ($this->option('alert')) {
            $this->alertAbout($report['checks']);

            return self::SUCCESS; // The scheduler would report the exit code as a failed task.
        }

        return ['ok' => 0, 'warning' => 1, 'critical' => 2][$report['status']];
    }

    /** Sent to the application's log channels, so to whatever they alert through. */
    private function alertAbout(array $checks): void
    {
        foreach ($checks as $check) {
            $key = "analytics:alert:{$check['name']}";
            $before = self::quietly(static fn () => Cache::get($key));
            if ($check['status'] === HealthReport::OK) {
                if ($before !== null) {
                    Log::info("Analytics recovered: {$check['name']}.", ['details' => $check['message']]);
                    self::quietly(static fn () => Cache::forget($key));
                }
            } elseif ($before !== $check['status']) {
                Log::log($check['status'] === HealthReport::CRITICAL ? 'critical' : 'warning', "Analytics health: {$check['name']}.", ['status' => $check['status'], 'details' => $check['message']]);
                self::quietly(static fn () => Cache::put($key, $check['status'], 3600));
            }
        }
    }

    private static function quietly(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (Throwable) {
            return null;
        }
    }
}
