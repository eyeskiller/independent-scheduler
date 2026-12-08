<?php

namespace Tests\Unit;

use Illuminate\Redis\Connections\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Scheduler\Infrastructure\Laravel\LaravelRedisMutex;

final class LaravelRedisMutexTest extends TestCase
{
    public function test_acquire_returns_lease_when_redis_sets_key(): void
    {
        $redis = new FakeRedisConn;
        $mutex = new LaravelRedisMutex($redis, new NullLogger, 'scheduler:', 'app-1');

        $lease = $mutex->acquire('overlap:fast-job', 60);

        $this->assertNotNull($lease);
        $this->assertSame('scheduler:overlap:fast-job', $lease->key);
        $this->assertSame('app-1', $lease->nodeId);
        $this->assertSame(60, $lease->ttlSeconds);
        $this->assertStringStartsWith('app-1:', $lease->token);
        $this->assertSame([$lease->token, 'EX', 60, 'NX'], $redis->lastSetArgs);
    }

    public function test_acquire_returns_null_when_key_exists(): void
    {
        $redis = new FakeRedisConn;
        $redis->setReturn = null;
        $mutex = new LaravelRedisMutex($redis, new NullLogger, 'scheduler:', 'app-2');

        $lease = $mutex->acquire('slot:fast-job:202612081000', 120);

        $this->assertNull($lease);
    }

    public function test_release_only_deletes_when_token_matches(): void
    {
        $redis = new FakeRedisConn;
        $mutex = new LaravelRedisMutex($redis, new NullLogger, 'scheduler:', 'app-1');
        $lease = $mutex->acquire('overlap:job', 60);
        $this->assertNotNull($lease);

        $redis->evalReturn = 0; // someone else owns it now
        $this->assertFalse($mutex->release($lease));
        $this->assertStringContainsString('del', $redis->lastEvalScript);
    }

    public function test_owner_can_release_own_lock(): void
    {
        $redis = new FakeRedisConn;
        $mutex = new LaravelRedisMutex($redis, new NullLogger, 'scheduler:', 'app-1');
        $lease = $mutex->acquire('overlap:job', 60);
        $this->assertNotNull($lease);

        $redis->evalReturn = 1;
        $this->assertTrue($mutex->release($lease));
    }

    public function test_refresh_extends_only_for_owner(): void
    {
        $redis = new FakeRedisConn;
        $mutex = new LaravelRedisMutex($redis, new NullLogger, 'scheduler:', 'app-1');
        $lease = $mutex->acquire('overlap:job', 60);
        $this->assertNotNull($lease);

        $redis->evalReturnQueue = [1, 0];
        $refreshed = $mutex->refresh($lease, 120);
        $this->assertNotNull($refreshed);
        $this->assertSame(120, $refreshed->ttlSeconds);
        $this->assertGreaterThanOrEqual($lease->expiresAt, $refreshed->expiresAt);
        $this->assertNull($mutex->refresh($lease, 300));
    }

    public function test_acquire_fails_closed_on_redis_error(): void
    {
        $redis = new FakeRedisConn;
        $redis->throwOnSet = new \RuntimeException('redis down');
        $mutex = new LaravelRedisMutex($redis, new NullLogger, 'scheduler:', 'app-1');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Redis mutex acquire failed');
        $mutex->acquire('overlap:job', 60);
    }

    public function test_invalid_ttl_is_rejected(): void
    {
        $redis = new FakeRedisConn;
        $mutex = new LaravelRedisMutex($redis, new NullLogger, 'scheduler:', 'app-1');
        $this->expectException(\InvalidArgumentException::class);
        $mutex->acquire('overlap:job', 0);
    }
}

final class FakeRedisConn extends Connection
{
    public mixed $setReturn = true;

    public mixed $evalReturn = 1;

    /** @var list<mixed> */
    public array $evalReturnQueue = [];

    public ?\Throwable $throwOnSet = null;

    public ?\Throwable $throwOnEval = null;

    public array $lastSetArgs = [];

    public string $lastEvalScript = '';

    public function __construct() {}

    public function createSubscription($channels, \Closure $callback, $method = 'subscribe'): void {}

    public function command($method, array $parameters = [])
    {
        return $this->__call($method, $parameters);
    }

    public function __call($method, $parameters)
    {
        if (strtolower((string) $method) === 'set') {
            if ($this->throwOnSet) {
                throw $this->throwOnSet;
            }
            $this->lastSetArgs = array_slice($parameters, 1);

            return $this->setReturn;
        }
        if (strtolower((string) $method) === 'eval') {
            if ($this->throwOnEval) {
                throw $this->throwOnEval;
            }
            $this->lastEvalScript = (string) ($parameters[0] ?? '');
            if ($this->evalReturnQueue !== []) {
                return array_shift($this->evalReturnQueue);
            }

            return $this->evalReturn;
        }
        throw new \BadMethodCallException("Unexpected method {$method}");
    }
}
