<?php

declare(strict_types=1);

namespace Scheduler\Contracts;

use Scheduler\DTO\MutexLease;

interface MutexInterface
{
    /**
     * Claim a key for the given number of seconds.
     *
     * Returns null when another owner holds the key. Backend errors must throw;
     * callers must not treat a backend outage as a free lock.
     */
    public function acquire(string $key, int $ttlSeconds): ?MutexLease;

    /**
     * Release a lease only if its token still owns the key.
     *
     * Returns false when the lease expired or no longer belongs to the caller.
     */
    public function release(MutexLease $lease): bool;

    /**
     * Extend a lease owned by the caller and return its updated metadata.
     *
     * Returns null when the lease expired or ownership was lost. Backend errors
     * throw, just as they do for acquire().
     */
    public function refresh(MutexLease $lease, int $ttlSeconds): ?MutexLease;
}
