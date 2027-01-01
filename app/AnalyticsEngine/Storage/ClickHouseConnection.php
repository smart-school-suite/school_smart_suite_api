<?php

namespace App\AnalyticsEngine\Storage;

use ClickHouse\Client\Client;
use ClickHouse\Laravel\Connection;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Access to the "clickhouse" connection of the installed package, and the meaning of its errors. */
class ClickHouseConnection
{
    /**
     * Server errors that say nothing about the data: overload, limits, read-only,
     * credentials, or a database, table or column that is not installed yet.
     */
    private const UNAVAILABLE_CODES = [16, 60, 81, 159, 160, 164, 192, 193, 194, 202, 203, 209, 210, 225, 236, 241, 242, 243, 252, 279, 285, 290, 319, 394, 425, 439, 497, 516, 999];

    /** Builds the Laravel connection with timeouts (registered by AnalyticsServiceProvider). */
    public static function make(array $config, string $name): Connection
    {
        $client = new Client(
            $config['host'], (int) $config['port'], $config['database'], $config['username'], (string) $config['password'],
            $config['transport'] ?? 'guzzle', (bool) ($config['https'] ?? false),
            new TimeoutTransportFactory($config, ['connect_timeout' => $config['connect_timeout'] ?? 3, 'timeout' => $config['timeout'] ?? 30]),
        );

        return new Connection($config['database'], '', ['name' => $name] + $config, $client);
    }

    public function get(?string $name = null): Connection
    {
        return DB::connection($name ?? config('analytics.clickhouse.connection'));
    }

    /** Runs a call and turns any failure into StoreUnavailable or StoreRejected. */
    public function call(callable $callback, ?string $connection = null): mixed
    {
        try {
            return $callback($this->get($connection));
        } catch (Throwable $e) {
            throw $this->explain($e);
        }
    }

    public function explain(Throwable $e): StoreUnavailable|StoreRejected
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof RequestException && $response = $cause->getResponse()) {
                $body = (string) $response->getBody();
                $code = (int) $response->getHeaderLine('X-ClickHouse-Exception-Code');
                if ($code === 0 && preg_match('/Code:\s*(\d+)/', $body, $match)) {
                    $code = (int) $match[1];
                }
                // ClickHouse quotes the data it could not read; keep only the start.
                $message = "ClickHouse error {$code} (HTTP {$response->getStatusCode()}): " . mb_substr(mb_scrub($body), 0, 200);
                $transient = $code === 0 || in_array($code, self::UNAVAILABLE_CODES, true);

                return $transient ? new StoreUnavailable($message, $code, $e) : new StoreRejected($message, $code, $e);
            }
        }
        // No answer at all: refused, timed out, DNS, connection lost.
        for ($root = $e; $root->getPrevious() !== null; $root = $root->getPrevious());

        return new StoreUnavailable('ClickHouse is unreachable: ' . class_basename($root) . ': ' . mb_substr($root->getMessage(), 0, 200), 0, $e);
    }
}
