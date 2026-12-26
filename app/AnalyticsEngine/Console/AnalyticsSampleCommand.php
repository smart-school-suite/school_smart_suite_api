<?php

namespace App\AnalyticsEngine\Console;

use App\AnalyticsEngine\AnalyticsManager;
use App\AnalyticsEngine\Recorders\SystemSampler;
use Illuminate\Console\Command;

class AnalyticsSampleCommand extends Command
{
    protected $signature = 'analytics:sample';

    protected $description = 'Record queue backlogs, database connections and host load (scheduled every minute)';

    public function handle(SystemSampler $sampler, AnalyticsManager $analytics): int
    {
        if ($analytics->enabled()) {
            $sampler->sample();
            $analytics->flush();
        }

        return self::SUCCESS;
    }
}
