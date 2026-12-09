<?php

namespace Tests\Feature;

use Illuminate\Redis\Connections\Connection;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Scheduler\Contracts\MutexInterface;
use Scheduler\Infrastructure\Laravel\LaravelRedisMutex;
use Symfony\Component\Process\Process;
use Tests\Support\Contracts\MutexAdapterContract;

#[Group('integration')]
final class RedisMutexIntegrationTest extends MutexAdapterContract
{
    private Connection $redis;

    private string $prefix;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prefix = 'test:scheduler:'.bin2hex(random_bytes(4)).':';

        try {
            $this->redis = $this->app->make('redis')->connection();
            $this->redis->ping();
        } catch (\Throwable $e) {
            $this->markTestSkipped('Redis not available for integration test: '.$e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->redis)) {
            try {
                $keys = $this->redis->keys($this->prefix.'*');
                foreach ($keys as $key) {
                    $this->redis->del($key);
                }
            } catch (\Throwable $e) {
                // ignore cleanup errors
            }
        }
        parent::tearDown();
    }

    protected function createMutex(string $nodeId): MutexInterface
    {
        return new LaravelRedisMutex($this->redis, new NullLogger, $this->prefix, $nodeId);
    }

    public function test_concurrent_processes_only_allow_one_owner_to_acquire_a_key(): void
    {
        $key = 'race:'.bin2hex(random_bytes(8));
        $readyKey = $this->prefix.'race-ready:'.bin2hex(random_bytes(8));
        $startKey = $this->prefix.'race-start:'.bin2hex(random_bytes(8));
        $doneKey = $this->prefix.'race-done:'.bin2hex(random_bytes(8));
        $worker = base_path('tests/Support/redis_mutex_contention_worker.php');
        $processes = [];

        try {
            foreach (['race-node-1', 'race-node-2'] as $nodeId) {
                $process = new Process([PHP_BINARY, $worker], base_path(), null, null, 15);
                $process->start(null, [
                    'SCHEDULER_TEST_READY_KEY' => $readyKey,
                    'SCHEDULER_TEST_START_KEY' => $startKey,
                    'SCHEDULER_TEST_DONE_KEY' => $doneKey,
                    'SCHEDULER_TEST_LOCK_KEY' => $key,
                    'SCHEDULER_TEST_LOCK_PREFIX' => $this->prefix,
                    'SCHEDULER_TEST_NODE_ID' => $nodeId,
                ]);
                $processes[] = $process;
            }

            $deadline = microtime(true) + 10;
            while ((int) $this->redis->get($readyKey) < 2 && microtime(true) < $deadline) {
                usleep(10_000);
            }
            $this->assertSame(2, (int) $this->redis->get($readyKey), 'Both contenders should reach the barrier.');

            $this->redis->set($startKey, '1', 'EX', 15);

            $results = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
                $results[] = trim($process->getOutput());
            }

            $this->assertEqualsCanonicalizing(['acquired', 'contended'], $results);
        } finally {
            $this->redis->set($startKey, '1', 'EX', 15);
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            }
        }
    }
}
