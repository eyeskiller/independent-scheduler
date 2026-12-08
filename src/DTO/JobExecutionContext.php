<?php

declare(strict_types=1);

namespace Scheduler\DTO;

use Scheduler\Contracts\JobHeartbeatInterface;

final readonly class JobExecutionContext
{
    public function __construct(
        public string $runId,
        public string $nodeId,
        public ScheduledTask $task,
        public string $scheduledSlot,
        public \DateTimeImmutable $dueAtUtc,
        public \DateTimeImmutable $startedAtUtc,
        public JobHeartbeatInterface $heartbeat,
    ) {}
}
