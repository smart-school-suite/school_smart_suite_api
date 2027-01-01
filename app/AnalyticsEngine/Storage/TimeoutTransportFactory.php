<?php

namespace App\AnalyticsEngine\Storage;

use ClickHouse\Client\Contracts\Transport;
use ClickHouse\Client\TransportFactory;
use ClickHouse\Client\Transports\Guzzle;

/**
 * The installed package's HTTP transport with timeouts, which it accepts but
 * has no configuration for (its default waits forever), reusing one HTTP
 * client so a worker keeps its connection open.
 */
class TimeoutTransportFactory extends TransportFactory
{
    private ?Transport $guzzle = null;

    public function __construct(array $config, private readonly array $options)
    {
        parent::__construct($config['host'], (int) $config['port'], $config['database'], $config['username'], (string) $config['password'], (bool) ($config['https'] ?? false));
    }

    protected function createGuzzleTransport(): Transport
    {
        return $this->guzzle ??= new Guzzle($this->host, $this->port, $this->database, $this->username, $this->password, $this->https, $this->options);
    }
}
