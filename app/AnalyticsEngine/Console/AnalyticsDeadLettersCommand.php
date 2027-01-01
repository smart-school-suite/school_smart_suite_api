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
        {--id=* : Only these dead letters, with --replay}
        {--replay : Put them back in the buffer, under their own event ids}
        {--json : Print them in full, with the event and every recorded failure}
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
            $this->info($buffer->replayDeadLetters($dataset, $this->option('id') === [] ? $limit : count($this->option('id')), $this->option('id')) . ' record(s) put back in the buffer.');
        } elseif ($this->option('purge')) {
            if (! $this->option('force') && ! $this->confirm("Delete every dead letter of {$dataset->value}? They cannot be recovered.")) {
                return self::SUCCESS;
            }
            $this->info($buffer->purgeDeadLetters($dataset) . ' record(s) deleted.');
        } elseif ($this->option('json')) {
            $this->line(json_encode($buffer->deadLetters($dataset, $limit), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        } else {
            $this->table(['Id', 'Event id', 'Failed', 'Attempts', 'Replays', 'Reason'], array_map(static fn ($letter) => [
                $letter['id'], $letter['event_id'] ?? '-', gmdate('Y-m-d H:i:s', $letter['failed_at']), $letter['attempts'], $letter['replays'], mb_substr($letter['reason'], 0, 80),
            ], $buffer->deadLetters($dataset, $limit)));
        }

        return self::SUCCESS;
    }
}
