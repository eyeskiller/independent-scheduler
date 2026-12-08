<?php

declare(strict_types=1);

namespace Scheduler\Contracts;

use Scheduler\DTO\ScheduledTask;

interface SchedulerInterface
{
    /**
     * Register a task with the scheduler adapter.
     *
     * Implementations must reject duplicate task IDs and invalid cron syntax.
     */
    public function register(ScheduledTask $task): void;

    /** @return list<ScheduledTask> Tasks registered by this adapter instance. */
    public function tasks(): array;
}
