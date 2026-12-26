<?php

namespace App\AnalyticsEngine\Console;

use App\AnalyticsEngine\Contracts\EventBuffer;
use App\AnalyticsEngine\Enums\Dataset;
use Illuminate\Console\Command;

class AnalyticsDeadLettersCommand extends Command
{
    protected $signature = 'analytics:dead-letters
        {dataset : The dataset to look at}
        {--limit=20 : Records to show or replay}
        {--replay : Put them back in the buffer}
        {--purge : Delete all of them}
        {--force : Do not ask before deleting}';

    protected $description = 'Show, replay or delete analytics records ClickHouse refused';

    public function handle(EventBuffer $buffer): int
    {
        $dataset = Dataset::tryFrom($this->argument('dataset'));
        if ($dataset === null) {
            $this->error('Unknown dataset. Use: ' . implode(', ', array_column(Dataset::cases(), 'value')));

            return self::INVALID;
        }
        $limit = max(1, (int) $this->option('limit'));

        if ($this->option('replay')) {
            $this->info($buffer->replayDeadLetters($dataset, $limit) . ' record(s) put back in the buffer.');
        } elseif ($this->option('purge')) {
            if (! $this->option('force') && ! $this->confirm("Delete every dead letter of {$dataset->value}? They cannot be recovered.")) {
                return self::SUCCESS;
            }
            $this->info($buffer->purgeDeadLetters($dataset) . ' record(s) deleted.');
        } else {
            $this->table(['Id', 'Reason', 'Event'], array_map(static fn ($letter) => [
                $letter['id'], mb_substr($letter['reason'], 0, 80), mb_substr($letter['event'], 0, 100),
            ], $buffer->deadLetters($dataset, $limit)));
        }

        return self::SUCCESS;
    }
}
