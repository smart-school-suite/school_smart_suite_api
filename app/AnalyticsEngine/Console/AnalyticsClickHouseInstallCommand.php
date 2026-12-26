<?php

namespace App\AnalyticsEngine\Console;

use App\AnalyticsEngine\Storage\SchemaInstaller;
use App\AnalyticsEngine\Storage\StoreRejected;
use App\AnalyticsEngine\Storage\StoreUnavailable;
use App\AnalyticsEngine\Support\RecordingGuard;
use Illuminate\Console\Command;

class AnalyticsClickHouseInstallCommand extends Command
{
    protected $signature = 'analytics:clickhouse-install {--pretend : Print the statements without connecting}';

    protected $description = 'Create or update the analytics tables in ClickHouse (database/clickhouse), and apply retention';

    public function handle(SchemaInstaller $installer, RecordingGuard $guard): int
    {
        if ($this->option('pretend')) {
            foreach ($installer->files() as $name => $statements) {
                $this->comment("-- {$name}");
                foreach ($statements as $statement) {
                    $this->line($statement . ";\n");
                }
            }

            return self::SUCCESS;
        }

        try {
            $applied = $guard->silently(fn () => $installer->install(fn (string $line) => $this->info($line)));
        } catch (StoreUnavailable|StoreRejected $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info($applied === 0 ? 'The schema is up to date.' : 'Done.');

        return self::SUCCESS;
    }
}
