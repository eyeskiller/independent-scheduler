<?php

use Illuminate\Contracts\Console\Kernel;
use Psr\Log\NullLogger;
use Scheduler\Infrastructure\Laravel\LaravelRedisMutex;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';

$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$redis = $app->make('redis')->connection();

$readyKey = getenv('SCHEDULER_TEST_READY_KEY');
$startKey = getenv('SCHEDULER_TEST_START_KEY');
$doneKey = getenv('SCHEDULER_TEST_DONE_KEY');
$lockKey = getenv('SCHEDULER_TEST_LOCK_KEY');
$lockPrefix = getenv('SCHEDULER_TEST_LOCK_PREFIX');
$nodeId = getenv('SCHEDULER_TEST_NODE_ID');

if (! $readyKey || ! $startKey || ! $doneKey || ! $lockKey || ! $lockPrefix || ! $nodeId) {
    fwrite(STDERR, "Missing mutex contention test configuration.\n");
    exit(2);
}

$redis->incr($readyKey);
$deadline = microtime(true) + 10;
while ((string) $redis->get($startKey) !== '1') {
    if (microtime(true) >= $deadline) {
        fwrite(STDERR, "Timed out waiting for the contention test barrier.\n");
        exit(3);
    }

    usleep(10_000);
}

$mutex = new LaravelRedisMutex($redis, new NullLogger, $lockPrefix, $nodeId);
$lease = $mutex->acquire($lockKey, 30);
$redis->incr($doneKey);

$deadline = microtime(true) + 10;
while ((int) $redis->get($doneKey) < 2) {
    if (microtime(true) >= $deadline) {
        fwrite(STDERR, "Timed out waiting for the competing mutex client.\n");
        exit(4);
    }

    usleep(10_000);
}

if ($lease !== null) {
    $mutex->release($lease);
    fwrite(STDOUT, "acquired\n");
} else {
    fwrite(STDOUT, "contended\n");
}
