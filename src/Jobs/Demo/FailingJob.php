<?php

declare(strict_types=1);

namespace Scheduler\Jobs\Demo;

use Psr\Log\LoggerInterface;
use Scheduler\Contracts\ScheduledJobInterface;
use Scheduler\Contracts\SchedulerEventStoreInterface;
use Scheduler\DTO\JobExecutionContext;

final class FailingJob implements ScheduledJobInterface
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly SchedulerEventStoreInterface $events,
    ) {}

    public function handle(JobExecutionContext $context): void
    {
        $this->logger->warning('demo.failing_job.started', [
            'task_id' => $context->task->id,
            'run_id' => $context->runId,
            'node_id' => $context->nodeId,
            'slot' => $context->scheduledSlot,
        ]);
        $this->events->record('job.log', $context->nodeId, $context->task->id, $context->runId, [
            'message' => 'FailingJob started and will throw a controlled exception',
        ]);

        throw new \RuntimeException('Controlled demo failure: downstream dependency unavailable.');
    }
}
