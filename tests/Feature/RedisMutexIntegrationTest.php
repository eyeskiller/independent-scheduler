<?php

namespace Tests\Feature;

use Illuminate\Redis\Connections\Connection;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Scheduler\Infrastructure\Laravel\LaravelRedisMutex;
use Tests\TestCase;

#[Group('integration')]
class RedisMutexIntegrationTest extends TestCase
{
    private Connection $redis;

    private string $prefix;

    protected function setUp(): void
    {
        parent::setUp();

        try {
            $this->redis = $this->app->make('redis')->connection();
            $this->redis->ping();
        } catch (\Throwable $e) {
            $this->markTestSkipped('Redis not available for integration test: '.$e->getMessage());
        }

        $this->prefix = 'test:scheduler:'.bin2hex(random_bytes(4)).':';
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

    public function test_two_mutex_clients_compete_for_same_lock_only_one_wins(): void
    {
        $key = 'slot:fast-job:202612081000';
        $mutexA = new LaravelRedisMutex($this->redis, new NullLogger, $this->prefix, 'app-1');
        $mutexB = new LaravelRedisMutex($this->redis, new NullLogger, $this->prefix, 'app-2');

        $leaseA = $mutexA->acquire($key, 30);
        $leaseB = $mutexB->acquire($key, 30);

        $this->assertNotNull($leaseA);
        $this->assertNull($leaseB, 'Second contender must not acquire lock');
        $this->assertNotSame('', $leaseA->token);
    }

    public function test_owner_can_release_and_then_other_can_acquire(): void
    {
        $key = 'overlap:slow-job';
        $mutexA = new LaravelRedisMutex($this->redis, new NullLogger, $this->prefix, 'app-1');
        $mutexB = new LaravelRedisMutex($this->redis, new NullLogger, $this->prefix, 'app-2');

        $leaseA = $mutexA->acquire($key, 30);
        $this->assertNotNull($leaseA);
        $this->assertTrue($mutexA->release($leaseA));

        $leaseB = $mutexB->acquire($key, 30);
        $this->assertNotNull($leaseB);
        $this->assertSame('app-2', $leaseB->nodeId);
    }

    public function test_expired_lock_can_be_acquired_by_other_owner(): void
    {
        $key = 'overlap:expire-job';
        $mutexA = new LaravelRedisMutex($this->redis, new NullLogger, $this->prefix, 'app-1');
        $mutexB = new LaravelRedisMutex($this->redis, new NullLogger, $this->prefix, 'app-2');

        $leaseA = $mutexA->acquire($key, 1);
        $this->assertNotNull($leaseA);
        sleep(2);

        $leaseB = $mutexB->acquire($key, 30);
        $this->assertNotNull($leaseB, 'Expired lock must be acquirable');
        $this->assertSame('app-2', $leaseB->nodeId);
    }

    public function test_old_owner_cannot_release_new_lock(): void
    {
        $key = 'overlap:stolen-safety';
        $mutexA = new LaravelRedisMutex($this->redis, new NullLogger, $this->prefix, 'app-1');
        $mutexB = new LaravelRedisMutex($this->redis, new NullLogger, $this->prefix, 'app-2');

        $leaseA = $mutexA->acquire($key, 1);
        $this->assertNotNull($leaseA);
        sleep(2);

        $leaseB = $mutexB->acquire($key, 30);
        $this->assertNotNull($leaseB);

        // Old owner tries to release after expiry + reacquire by B.
        $this->assertFalse($mutexA->release($leaseA));
        $this->assertSame($leaseB->token, $this->redis->get($this->prefix.$key));
    }
}
