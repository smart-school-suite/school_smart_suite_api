<?php

// "artisan" with the analytics engine connected, for tests that start its worker
// as a process of its own. The application itself does not load the engine.
require __DIR__ . '/../vendor/autoload.php';

$app = require __DIR__ . '/../bootstrap/app.php';
$app->register(App\Providers\AnalyticsServiceProvider::class);

exit($app->handleCommand(new Symfony\Component\Console\Input\ArgvInput));
