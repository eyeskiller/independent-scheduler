<?php

namespace Tests\Support\Contracts;

use Scheduler\Contracts\MutexInterface;
use Tests\TestCase;

abstract class MutexAdapterContract extends TestCase
{
    abstract protected function createMutex(string $nodeId): MutexInterface;

    public function test_only_one_owner_can_acquire_a_key(): void
    {
        $key = $this->key();
        $first = $this->createMutex('contract-node-1');
        $second = $this->createMutex('contract-node-2');

        $lease = $first->acquire($key, 30);

        $this->assertNotNull($lease);
        $this->assertNull($second->acquire($key, 30));
        $this->assertTrue($first->release($lease));
    }

    public function test_releasing_a_lease_allows_another_owner_to_acquire(): void
    {
        $key = $this->key();
        $first = $this->createMutex('contract-node-1');
        $second = $this->createMutex('contract-node-2');

        $lease = $first->acquire($key, 30);
        $this->assertNotNull($lease);
        $this->assertTrue($first->release($lease));

        $nextLease = $second->acquire($key, 30);

        $this->assertNotNull($nextLease);
        $this->assertSame('contract-node-2', $nextLease->nodeId);
        $this->assertTrue($second->release($nextLease));
    }

    public function test_owner_can_refresh_its_lease(): void
    {
        $mutex = $this->createMutex('contract-node');
        $lease = $mutex->acquire($this->key(), 30);
        $this->assertNotNull($lease);

        $refreshed = $mutex->refresh($lease, 60);

        $this->assertNotNull($refreshed);
        $this->assertSame($lease->key, $refreshed->key);
        $this->assertSame($lease->token, $refreshed->token);
        $this->assertSame(60, $refreshed->ttlSeconds);
        $this->assertTrue($mutex->release($refreshed));
    }

    public function test_expired_lease_cannot_release_a_new_owners_lock(): void
    {
        $key = $this->key();
        $first = $this->createMutex('contract-node-1');
        $second = $this->createMutex('contract-node-2');

        $expiredLease = $first->acquire($key, 1);
        $this->assertNotNull($expiredLease);
        sleep(2);

        $currentLease = $second->acquire($key, 30);

        $this->assertNotNull($currentLease);
        $this->assertFalse($first->release($expiredLease));
        $this->assertTrue($second->release($currentLease));
    }

    private function key(): string
    {
        return 'contract:'.bin2hex(random_bytes(8));
    }
}
