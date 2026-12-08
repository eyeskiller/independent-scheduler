<?php

declare(strict_types=1);

namespace Scheduler\Contracts;

interface JobHeartbeatInterface
{
    /**
     * Extend the current job's overlap lease.
     *
     * Implementations throw when the lease is lost or the lock backend fails.
     */
    public function heartbeat(): void;
}
