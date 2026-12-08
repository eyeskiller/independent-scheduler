<?php

declare(strict_types=1);

namespace Scheduler\Infrastructure\Laravel;

use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Scheduler\Contracts\MutexInterface;
use Scheduler\DTO\MutexLease;
use Throwable;

final class LaravelRedisMutex implements MutexInterface
{
    private const RELEASE_SCRIPT = <<<'LUA'
if redis.call("get", KEYS[1]) == ARGV[1] then
    return redis.call("del", KEYS[1])
end
return 0
LUA;

    private const REFRESH_SCRIPT = <<<'LUA'
if redis.call("get", KEYS[1]) == ARGV[1] then
    return redis.call("expire", KEYS[1], ARGV[2])
end
return 0
LUA;

    public function __construct(
        private readonly Connection $redis,
        private readonly LoggerInterface $logger,
        private readonly string $prefix = 'scheduler:',
        private readonly string $nodeId = 'unknown-node',
    ) {}

    public function acquire(string $key, int $ttlSeconds): ?MutexLease
    {
        $this->assertTtl($ttlSeconds);
        $token = $this->generateToken();
        $namespaced = $this->prefix.$key;
        $now = time();

        try {
            // Atomic SET key token NX EX ttl
            $result = $this->redis->set($namespaced, $token, 'EX', $ttlSeconds, 'NX');
            $acquired = $result === true || $result === 'OK' || $result === 1;
        } catch (Throwable $e) {
            $this->logger->error('mutex.acquire.redis_error', [
                'key' => $namespaced,
                'node_id' => $this->nodeId,
                'error' => $e->getMessage(),
            ]);
            // Fail closed: do not execute without a required distributed lock.
            throw new \RuntimeException('Redis mutex acquire failed: '.$e->getMessage(), 0, $e);
        }

        if (! $acquired) {
            return null;
        }

        return new MutexLease(
            key: $namespaced,
            token: $token,
            ttlSeconds: $ttlSeconds,
            acquiredAt: $now,
            expiresAt: $now + $ttlSeconds,
            nodeId: $this->nodeId,
        );
    }

    public function release(MutexLease $lease): bool
    {
        try {
            $result = $this->redis->eval(self::RELEASE_SCRIPT, 1, $lease->key, $lease->token);

            return (int) $result === 1;
        } catch (Throwable $e) {
            $this->logger->error('mutex.release.redis_error', [
                'key' => $lease->key,
                'node_id' => $this->nodeId,
                'error' => $e->getMessage(),
            ]);
            throw new \RuntimeException('Redis mutex release failed: '.$e->getMessage(), 0, $e);
        }
    }

    public function refresh(MutexLease $lease, int $ttlSeconds): ?MutexLease
    {
        $this->assertTtl($ttlSeconds);
        try {
            $result = $this->redis->eval(self::REFRESH_SCRIPT, 1, $lease->key, $lease->token, $ttlSeconds);
            if ((int) $result !== 1) {
                return null;
            }

            $now = time();

            return new MutexLease(
                key: $lease->key,
                token: $lease->token,
                ttlSeconds: $ttlSeconds,
                acquiredAt: $lease->acquiredAt,
                expiresAt: $now + $ttlSeconds,
                nodeId: $lease->nodeId,
            );
        } catch (Throwable $e) {
            $this->logger->error('mutex.refresh.redis_error', [
                'key' => $lease->key,
                'node_id' => $this->nodeId,
                'error' => $e->getMessage(),
            ]);
            throw new \RuntimeException('Redis mutex refresh failed: '.$e->getMessage(), 0, $e);
        }
    }

    private function generateToken(): string
    {
        return $this->nodeId.':'.Str::uuid()->toString().':'.bin2hex(random_bytes(16));
    }

    private function assertTtl(int $ttlSeconds): void
    {
        if ($ttlSeconds < 1 || $ttlSeconds > 86400) {
            throw new \InvalidArgumentException('TTL must be between 1 and 86400 seconds.');
        }
    }
}
