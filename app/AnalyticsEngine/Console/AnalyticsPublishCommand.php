<?php

namespace App\AnalyticsEngine\Console;

use App\AnalyticsEngine\Broadcasting\AnalyticsPublisher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class AnalyticsPublishCommand extends Command
{
    protected $signature = 'analytics:publish
        {--once : Publish one round and exit}
        {--max-time=3600 : Seconds after which the process exits, to be restarted (0: never)}';

    protected $description = 'Send aggregated analytics to the dashboards through the broadcaster (Ably), continuously';

    private bool $stop = false;

    public function handle(AnalyticsPublisher $publisher): int
    {
        if (! config('analytics.enabled') || ! config('analytics.publishing.enabled')) {
            $this->warn('Publishing is disabled (ANALYTICS_ENABLED, ANALYTICS_PUBLISHING_ENABLED).');

            return self::SUCCESS;
        }
        $this->trap([SIGTERM, SIGINT, SIGQUIT], function () {
            $this->stop = true;
        });

        $started = time();
        do {
            $next = microtime(true) + config('analytics.publishing.interval_seconds');
            try {
                $sent = $publisher->publish();
                $this->line("Published {$sent} update(s)", verbosity: 'v');
            } catch (Throwable $e) {
                Log::warning('An analytics publishing round failed.', ['error' => class_basename($e) . ': ' . mb_substr($e->getMessage(), 0, 300)]);
                if ($this->option('once')) {
                    $this->error($e->getMessage());

                    return self::FAILURE;
                }
            }
            while (! $this->option('once') && ! $this->stop && ($left = $next - microtime(true)) > 0) {
                usleep((int) (min($left, 0.25) * 1e6));
            }
        } while (! $this->option('once') && ! $this->stop && ((int) $this->option('max-time') === 0 || time() - $started < (int) $this->option('max-time')));
        $publisher->resign();

        return self::SUCCESS;
    }
}
