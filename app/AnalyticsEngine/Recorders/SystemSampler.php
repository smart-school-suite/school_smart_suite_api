<?php

namespace App\AnalyticsEngine\Recorders;

use App\AnalyticsEngine\AnalyticsManager;
use App\AnalyticsEngine\Contracts\EventBuffer;
use App\AnalyticsEngine\Enums\Dataset;
use App\AnalyticsEngine\Support\AnalyticsRedis;
use App\AnalyticsEngine\Support\RecordingGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Throwable;

/** Measures what no request or job shows: backlogs, connections, memory, disk. Run by analytics:sample. */
class SystemSampler
{
    public function __construct(
        private readonly AnalyticsManager $analytics,
        private readonly EventBuffer $buffer,
        private readonly AnalyticsRedis $redis,
        private readonly RecordingGuard $guard,
    ) {}

    public function sample(): void
    {
        // Each reading stands alone: one that fails must not hide the others.
        foreach (['queues' => $this->queues(...), 'buffers' => $this->buffers(...), 'mysql' => $this->mysql(...), 'redis' => $this->redis(...), 'host' => $this->host(...)] as $name => $read) {
            try {
                $gauges = $this->guard->silently($read);
            } catch (Throwable $e) {
                Log::warning('An analytics sample failed.', ['sample' => $name, 'error' => class_basename($e) . ': ' . mb_substr($e->getMessage(), 0, 200)]);
                continue;
            }
            foreach ($gauges as [$metric, $value, $labels, $unit]) {
                $this->analytics->gauge($metric, $value, $labels, $unit);
            }
        }
    }

    private function queues(): array
    {
        $gauges = [];
        foreach (config('analytics.jobs.monitored_queues') as $monitored) {
            [$connection, $queue] = str_contains($monitored, ':') ? explode(':', $monitored, 2) : [config('queue.default'), $monitored];
            $gauges[] = ['queue.backlog', Queue::connection($connection)->size($queue), ['connection' => $connection, 'queue' => $queue], 'jobs'];
        }

        return $gauges;
    }

    private function buffers(): array
    {
        $gauges = [];
        foreach (Dataset::cases() as $dataset) {
            $stats = $this->buffer->stats($dataset);
            $gauges[] = ['analytics.buffer_length', $stats['length'], ['dataset' => $dataset->value], 'records'];
            $gauges[] = ['analytics.dead_letters', $stats['dead'], ['dataset' => $dataset->value], 'records'];
        }

        return $gauges;
    }

    private function mysql(): array
    {
        $connection = DB::connection();
        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return [];
        }
        $read = static fn (string $sql): float => (float) (array_values((array) ($connection->selectOne($sql) ?? []))[1] ?? 0);
        $used = $read("SHOW GLOBAL STATUS LIKE 'Threads_connected'");
        $max = $read("SHOW GLOBAL VARIABLES LIKE 'max_connections'");
        $labels = ['connection' => (string) $connection->getName()];

        return [
            ['database.connections', $used, $labels, 'connections'],
            ['database.connections_used', $max > 0 ? round($used / $max * 100, 1) : 0, $labels, 'percent'],
        ];
    }

    private function redis(): array
    {
        if (config('analytics.driver') !== 'redis') {
            return [];
        }
        $info = $this->redis->connection()->command('info') ?: [];

        return [
            ['redis.memory_used', (int) ($info['used_memory'] ?? 0), [], 'bytes'],
            ['redis.clients', (int) ($info['connected_clients'] ?? 0), [], 'connections'],
        ];
    }

    private function host(): array
    {
        $labels = ['host' => (string) gethostname()];
        $gauges = [];
        if (function_exists('sys_getloadavg') && $load = sys_getloadavg()) {
            $gauges[] = ['host.load', round($load[0], 2), $labels, ''];
        }
        $free = @disk_free_space(storage_path());
        $total = @disk_total_space(storage_path());
        if ($free !== false && $total) {
            $gauges[] = ['host.disk_used', round(100 - $free / $total * 100, 1), $labels, 'percent'];
        }
        $memory = @file_get_contents('/proc/meminfo') ?: '';
        if (preg_match('/MemTotal:\s+(\d+)/', $memory, $all) && preg_match('/MemAvailable:\s+(\d+)/', $memory, $available)) {
            $gauges[] = ['host.memory_used', round(100 - $available[1] / $all[1] * 100, 1), $labels, 'percent'];
        }

        return $gauges;
    }
}
