<?php

declare(strict_types=1);

namespace Scheduler\Services;

use Scheduler\Contracts\JobHeartbeatInterface;
use Scheduler\Contracts\MutexInterface;
use Scheduler\DTO\MutexLease;
use Scheduler\Exceptions\LeaseLostException;

final class MutexLeaseHeartbeat implements JobHeartbeatInterface
{
    private MutexLease $lease;

    public function __construct(
        private readonly MutexInterface $mutex,
        MutexLease $lease,
        private readonly int $ttlSeconds,
    ) {
        $this->lease = $lease;
    }

    public function heartbeat(): void
    {
        $lease = $this->mutex->refresh($this->lease, $this->ttlSeconds);
        if ($lease === null) {
            throw new LeaseLostException('The scheduled job lost its overlap lease.');
        }

        $this->lease = $lease;
    }
}
