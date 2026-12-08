<?php

declare(strict_types=1);

namespace Scheduler\Jobs\Demo;

use Psr\Log\LoggerInterface;
use Scheduler\Contracts\ScheduledJobInterface;
use Scheduler\Contracts\SchedulerEventStoreInterface;
use Scheduler\DTO\JobExecutionContext;

final class FastJob implements ScheduledJobInterface
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly SchedulerEventStoreInterface $events,
    ) {}

    public function handle(JobExecutionContext $context): void
    {
        $this->logger->info('demo.fast_job.started', $this->payload($context));
        $this->events->record('job.log', $context->nodeId, $context->task->id, $context->runId, [
            'message' => 'FastJob started',
        ]);

        sleep(2);

        $this->events->record('job.log', $context->nodeId, $context->task->id, $context->runId, [
            'message' => 'FastJob completed',
        ]);
        $this->logger->info('demo.fast_job.completed', $this->payload($context));
    }

    /** @return array<string, string> */
    private function payload(JobExecutionContext $context): array
    {
        return [
            'task_id' => $context->task->id,
            'run_id' => $context->runId,
            'node_id' => $context->nodeId,
            'slot' => $context->scheduledSlot,
        ];
    }
}
