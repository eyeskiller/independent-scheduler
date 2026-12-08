<?php

declare(strict_types=1);

namespace Scheduler\Contracts;

use Scheduler\DTO\ScheduledRun;

interface ScheduledRunStoreInterface
{
    public function create(ScheduledRun $run): void;

    /** @param array<string, mixed> $metadata */
    public function finish(
        string $runId,
        string $status,
        ?int $durationMs,
        ?string $errorClass = null,
        ?string $errorMessage = null,
        array $metadata = [],
    ): void;
}
