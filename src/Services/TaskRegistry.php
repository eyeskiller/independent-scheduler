<?php

declare(strict_types=1);

namespace Scheduler\Services;

use Scheduler\DTO\ScheduledTask;
use Scheduler\Jobs\Demo\FailingJob;
use Scheduler\Jobs\Demo\FastJob;
use Scheduler\Jobs\Demo\SlowJob;

final class TaskRegistry
{
    /** @return list<ScheduledTask> */
    public function all(): array
    {
        $tasks = [
            new ScheduledTask(
                id: 'fast-job',
                cronExpression: '* * * * *',
                jobClass: FastJob::class,
                timezone: 'UTC',
                preventOverlapping: true,
                singleExecutionPerSlot: true,
                mutexTtlSeconds: 120,
                enabled: true,
            ),
            new ScheduledTask(
                id: 'slow-job',
                cronExpression: '* * * * *',
                jobClass: SlowJob::class,
                timezone: 'UTC',
                preventOverlapping: true,
                singleExecutionPerSlot: true,
                mutexTtlSeconds: 30,
                enabled: true,
            ),
            new ScheduledTask(
                id: 'failing-job',
                cronExpression: '* * * * *',
                jobClass: FailingJob::class,
                timezone: 'UTC',
                preventOverlapping: true,
                singleExecutionPerSlot: true,
                mutexTtlSeconds: 120,
                enabled: true,
            ),
        ];

        return $tasks;
    }
}
