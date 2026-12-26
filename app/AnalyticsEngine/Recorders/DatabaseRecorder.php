<?php

namespace App\AnalyticsEngine\Recorders;

use App\AnalyticsEngine\AnalyticsManager;
use App\AnalyticsEngine\Enums\EventCategory;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Throwable;

/**
 * Database use of each request and job. Per query it adds to a few numbers in
 * memory; one summary per connection is recorded at the end. Only slow
 * queries are recorded one by one, as a fingerprint and a statement without
 * values.
 *
 * Covers every Laravel connection: MySQL, and MongoDB, whose package raises the
 * same event for each command.
 */
class DatabaseRecorder
{
    private const DEADLOCK = [1213, 1205];
    private const CONNECTION_LOST = [2002, 2003, 2005, 2006, 2013, 1040, 1045, 1203];

    /** @var array<string, array<string, int|float|string>> by connection */
    private array $totals = [];
    /** @var array<int, array<string, mixed>> */
    private array $slow = [];
    /** @var array<string, float> open transactions: connection => start */
    private array $transactions = [];

    public function __construct(private readonly AnalyticsManager $analytics) {}

    public function register(Dispatcher $events): void
    {
        $events->listen(QueryExecuted::class, $this->query(...));
        $events->listen(TransactionBeginning::class, $this->began(...));
        $events->listen(TransactionCommitted::class, fn ($event) => $this->ended($event, false));
        $events->listen(TransactionRolledBack::class, fn ($event) => $this->ended($event, true));
    }

    public function query(QueryExecuted $event): void
    {
        $driver = $event->connection->getDriverName();
        if ($driver === 'clickhouse' || ! $this->analytics->enabled()) {
            return;
        }
        $time = (float) $event->time;
        $totals = &$this->totalsOf($event->connectionName, $driver);
        $totals['query_count']++;
        $totals['duration_ms'] += $time;
        $totals['max_ms'] = max($totals['max_ms'], $time);

        if ($time >= config('analytics.database.slow_query_ms')) {
            $totals['slow_count']++;
            if (count($this->slow) < config('analytics.database.max_slow_queries')) {
                $statement = self::normalise($event->sql, $driver);
                $this->slow[] = [
                    'connection' => $event->connectionName,
                    'driver' => $driver,
                    'duration_ms' => $time,
                    'max_ms' => $time,
                    'fingerprint' => sha1($statement),
                    'statement' => config('analytics.database.capture_statement') ? $statement : '',
                ];
            }
        }
    }

    public function began(TransactionBeginning $event): void
    {
        // Nested levels are savepoints of the transaction already being timed.
        $this->transactions[$event->connectionName] ??= hrtime(true);
    }

    private function ended(TransactionCommitted|TransactionRolledBack $event, bool $rolledBack): void
    {
        $started = $this->transactions[$event->connectionName] ?? null;
        if ($started === null || $event->connection->transactionLevel() > 0) {
            return;
        }
        unset($this->transactions[$event->connectionName]);
        if (! $this->analytics->enabled()) {
            return;
        }
        $totals = &$this->totalsOf($event->connectionName, $event->connection->getDriverName());
        $totals['transaction_count']++;
        $totals['transaction_ms'] += (hrtime(true) - $started) / 1e6;
        $totals['rollback_count'] += (int) $rolledBack;
    }

    /** Records and forgets what was gathered. $origin: the route or job it belongs to. */
    public function report(string $origin): void
    {
        [$totals, $slow] = [$this->totals, $this->slow];
        $this->discard();
        foreach ($totals as $connection => $values) {
            $this->analytics->record('database.summary', ['connection' => $connection, 'origin' => $origin] + array_map(
                static fn ($value) => is_float($value) ? round($value, 3) : $value,
                $values,
            ), category: EventCategory::Database);
        }
        foreach ($slow as $query) {
            $this->analytics->record('database.slow_query', $query + ['origin' => $origin], category: EventCategory::Database);
        }
    }

    public function discard(): void
    {
        $this->totals = [];
        $this->slow = [];
        $this->transactions = [];
    }

    /** Failed queries that reach the exception handler; ones the code catches are not seen. */
    public function failure(Throwable $e): void
    {
        for ($cause = $e; $cause !== null && ! $cause instanceof QueryException; $cause = $cause->getPrevious());
        if ($cause === null || $cause->getConnectionName() === config('analytics.clickhouse.connection')) {
            return;
        }
        $code = (int) ($cause->errorInfo[1] ?? 0);
        $driver = (string) config("database.connections.{$cause->getConnectionName()}.driver");
        $properties = [
            'connection' => $cause->getConnectionName(),
            'driver' => $driver,
            'error_code' => $code !== 0 ? (string) $code : (string) $cause->getCode(),
            'fingerprint' => sha1(self::normalise($cause->getSql(), $driver)),
            'origin' => $this->analytics->origin(),
        ];
        $this->analytics->record('database.error', $properties, category: EventCategory::Database);
        if (in_array($code, self::DEADLOCK, true)) {
            $this->analytics->record('database.deadlock', $properties, category: EventCategory::Database);
        } elseif (in_array($code, self::CONNECTION_LOST, true)) {
            $this->analytics->record('database.connection_failed', $properties, category: EventCategory::Database);
        }
    }

    /** The shape of a statement: values removed, lists collapsed. */
    public static function normalise(string $sql, string $driver): string
    {
        if ($driver === 'mongodb') {
            // The "statement" is the whole command with its data: keep the verb and the collection.
            $command = json_decode($sql, true);
            $verb = is_array($command) ? (string) array_key_first($command) : '';

            return $verb === '' ? 'command' : mb_substr($verb . ' ' . (is_string($command[$verb]) ? $command[$verb] : ''), 0, 200);
        }
        $sql = preg_replace([
            "/'(?:[^'\\\\]|\\\\.|'')*'/s",      // text
            '/"(?:[^"\\\\]|\\\\.)*"(?=\s*(?:,|\)|$))/s', // double-quoted values (MySQL)
            '/\b0x[0-9a-f]+\b/i',
            '/(?<![\w`"])-?\d+(?:\.\d+)?\b/',
            '/\s+/',
            '/\(\s*\?(?:\s*,\s*\?)+\s*\)/',      // (?, ?, ?) => (?)
            '/\(\?\)(?:\s*,\s*\(\?\))+/',        // (?), (?) => (?)
        ], ['?', '?', '?', '?', ' ', '(?)', '(?)'], $sql) ?? 'unreadable';

        return mb_substr(mb_scrub(trim($sql)), 0, 500);
    }

    private function &totalsOf(string $connection, string $driver): array
    {
        if (! isset($this->totals[$connection])) {
            $this->totals[$connection] = [
                'driver' => $driver, 'query_count' => 0, 'slow_count' => 0, 'duration_ms' => 0.0, 'max_ms' => 0.0,
                'transaction_count' => 0, 'transaction_ms' => 0.0, 'rollback_count' => 0,
            ];
        }

        return $this->totals[$connection];
    }
}
