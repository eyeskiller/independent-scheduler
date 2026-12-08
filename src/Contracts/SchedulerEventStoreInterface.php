<?php

declare(strict_types=1);

namespace Scheduler\Contracts;

interface SchedulerEventStoreInterface
{
    /** @param array<string, mixed> $metadata */
    public function record(
        string $type,
        string $nodeId,
        ?string $taskId = null,
        ?string $runId = null,
        array $metadata = [],
    ): void;
}
