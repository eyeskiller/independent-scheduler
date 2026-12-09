<?php

namespace Tests\Support\Contracts;

use InvalidArgumentException;
use Scheduler\Contracts\SchedulerInterface;
use Scheduler\DTO\ScheduledTask;
use Tests\TestCase;

abstract class SchedulerAdapterContract extends TestCase
{
    abstract protected function createScheduler(): SchedulerInterface;

    public function test_adapter_starts_with_no_registered_tasks(): void
    {
        $this->assertSame([], $this->createScheduler()->tasks());
    }

    public function test_adapter_registers_and_returns_a_task(): void
    {
        $scheduler = $this->createScheduler();
        $task = $this->task();

        $scheduler->register($task);

        $this->assertSame([$task], $scheduler->tasks());
    }

    public function test_adapter_rejects_duplicate_task_ids(): void
    {
        $scheduler = $this->createScheduler();
        $task = $this->task();
        $scheduler->register($task);

        $this->expectException(InvalidArgumentException::class);
        $scheduler->register($task);
    }

    public function test_adapter_rejects_invalid_cron_expressions(): void
    {
        $scheduler = $this->createScheduler();

        $this->expectException(InvalidArgumentException::class);
        $scheduler->register($this->task(cronExpression: 'not a cron'));
    }

    private function task(string $id = 'contract-task', string $cronExpression = '* * * * *'): ScheduledTask
    {
        return new ScheduledTask($id, $cronExpression, SchedulerContractJob::class);
    }
}
