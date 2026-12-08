<?php

declare(strict_types=1);

namespace Scheduler\DTO;

final readonly class ScheduledRun
{
    public function __construct(
        public string $runId,
        public string $taskId,
        public string $jobClass,
        public string $nodeId,
        public string $scheduledSlot,
        public \DateTimeImmutable $startedAtUtc,
        public ?\DateTimeImmutable $finishedAtUtc,
        public ?int $durationMs,
        public string $status,
        public bool $lockAcquired,
        public ?string $errorClass = null,
        public ?string $errorMessage = null,
        /** @var array<string, mixed> */
        public array $metadata = [],
    ) {
    }
}
