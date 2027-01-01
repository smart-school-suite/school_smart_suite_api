<?php

use Illuminate\Support\Str;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Database Connection Name
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the database connections below you wish
    | to use as your default connection for database operations. This is
    | the connection which will be utilized unless another connection
    | is explicitly specified when you execute a query / statement.
    |
    */

    'default' => env('MYSQL_DB_CONNECTION', 'mysql'),

    /*
    |--------------------------------------------------------------------------
    | Database Connections
    |--------------------------------------------------------------------------
    |
    | Below are all of the database connections defined for your application.
    | An example configuration is provided for each database system which
    | is supported by Laravel. You're free to add / remove connections.
    |
    */

    'connections' => [

        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DB_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
        ],

        'mysql' => [
            'driver' => 'mysql',
            'url' => env('MYSQL_DB_URL'),
            'host' => env('MYSQL_DB_HOST', '127.0.0.1'),
            'port' => env('MYSQL_DB_PORT', '3306'),
            'database' => env('MYSQL_DB_DATABASE', 'laravel'),
            'username' => env('MYSQL_DB_USERNAME', 'root'),
            'password' => env('MYSQL_DB_PASSWORD', ''),
            'unix_socket' => env('MYSQL_DB_SOCKET', ''),
            'charset' => env('MYSQL_DB_CHARSET', 'utf8mb4'),
            'collation' => env('MYSQL_DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                PDO::MYSQL_ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'mariadb' => [
            'driver' => 'mariadb',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                PDO::MYSQL_ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ],

        'sqlsrv' => [
            'driver' => 'sqlsrv',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', 'localhost'),
            'port' => env('DB_PORT', '1433'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            // 'encrypt' => env('DB_ENCRYPT', 'yes'),
            // 'trust_server_certificate' => env('DB_TRUST_SERVER_CERTIFICATE', 'false'),
        ],

        'mongodb' => [
            'driver' => 'mongodb',
            'dsn' => env('MONGO_DB_URI', 'mongodb://localhost:27017'),
            'database' => env('MONGO_DB_DATABASE', 'sss_analytics'),
        ],

        // Analytics storage (config/analytics.php). Never the default connection,
        // and "php artisan migrate" does not touch it: see analytics:clickhouse-install.
        'clickhouse' => [
            'driver' => 'clickhouse',
            'host' => env('CLICKHOUSE_HOST') ?: '127.0.0.1',
            'port' => (int) (env('CLICKHOUSE_PORT') ?: 8123),
            'database' => env('CLICKHOUSE_DATABASE') ?: 'sss_analytics',
            'username' => env('CLICKHOUSE_USERNAME') ?: 'default',
            'password' => env('CLICKHOUSE_PASSWORD') ?? '',
            'https' => (bool) env('CLICKHOUSE_HTTPS', false),
            'transport' => 'guzzle',
            'connect_timeout' => (float) env('CLICKHOUSE_CONNECT_TIMEOUT', 3),
            'timeout' => (float) env('CLICKHOUSE_TIMEOUT', 30),
        ],

        // Optional: a user that reports read with, held to one school or branch by row
        // policies. Without a name reports use the connection above.
        'clickhouse_reader' => [
            'driver' => 'clickhouse',
            'host' => env('CLICKHOUSE_HOST') ?: '127.0.0.1',
            'port' => (int) (env('CLICKHOUSE_PORT') ?: 8123),
            'database' => env('CLICKHOUSE_DATABASE') ?: 'sss_analytics',
            'username' => env('CLICKHOUSE_READER_USERNAME') ?: '',
            'password' => env('CLICKHOUSE_READER_PASSWORD') ?? '',
            'https' => (bool) env('CLICKHOUSE_HTTPS', false),
            'transport' => 'guzzle',
            'connect_timeout' => (float) env('CLICKHOUSE_CONNECT_TIMEOUT', 3),
            'timeout' => (float) env('CLICKHOUSE_TIMEOUT', 30),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Migration Repository Table
    |--------------------------------------------------------------------------
    |
    | This table keeps track of all the migrations that have already run for
    | your application. Using this information, we can determine which of
    | the migrations on disk haven't actually been run on the database.
    |
    */

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Redis Databases
    |--------------------------------------------------------------------------
    |
    | Redis is an open source, fast, and advanced key-value store that also
    | provides a richer body of commands than a typical key-value system
    | such as Memcached. You may define your connection settings here.
    |
    */

    'redis' => [

        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => env('REDIS_PREFIX', Str::slug(env('APP_NAME', 'laravel'), '_') . '_database_'),
        ],

        'default' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
        ],

        'cache' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_CACHE_DB', '1'),
        ],

        // Buffers, live counters and response cache of the analytics engine. Short
        // timeouts: a slow Redis must not hold a PHP worker after the response.
        // Without ANALYTICS_REDIS_HOST it is the server above, with its credentials.
        'analytics' => [
            'url' => env('ANALYTICS_REDIS_URL') ?: (env('ANALYTICS_REDIS_HOST') ? null : env('REDIS_URL')),
            'host' => env('ANALYTICS_REDIS_HOST') ?: env('REDIS_HOST', '127.0.0.1'),
            'username' => env('ANALYTICS_REDIS_USERNAME') ?: (env('ANALYTICS_REDIS_HOST') ? null : env('REDIS_USERNAME')),
            'password' => env('ANALYTICS_REDIS_PASSWORD') ?: (env('ANALYTICS_REDIS_HOST') ? null : env('REDIS_PASSWORD')),
            'port' => env('ANALYTICS_REDIS_PORT') ?: env('REDIS_PORT', '6379'),
            // Not "?:", which would take database 0 for empty.
            'database' => in_array(env('ANALYTICS_REDIS_DB'), [null, ''], true) ? '2' : env('ANALYTICS_REDIS_DB'),
            'timeout' => (float) env('ANALYTICS_REDIS_TIMEOUT', 0.5),
            'read_timeout' => (float) env('ANALYTICS_REDIS_READ_TIMEOUT', 5),
        ],

    ],

];
