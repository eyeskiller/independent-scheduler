<?php

declare(strict_types=1);

namespace Scheduler\Jobs\Demo;

use Psr\Log\LoggerInterface;
use Scheduler\Contracts\ScheduledJobInterface;
use Scheduler\Contracts\SchedulerEventStoreInterface;
use Scheduler\DTO\JobExecutionContext;

final class SlowJob implements ScheduledJobInterface
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly SchedulerEventStoreInterface $events,
    ) {}

    public function handle(JobExecutionContext $context): void
    {
        $this->logger->info('demo.slow_job.started', $this->payload($context));
        $this->events->record('job.log', $context->nodeId, $context->task->id, $context->runId, [
            'message' => 'SlowJob started (will run ~75s)',
        ]);

        // Sleep in chunks so signals/shutdown are more responsive and logs show liveness.
        for ($i = 1; $i <= 15; $i++) {
            sleep(5);
            $context->heartbeat->heartbeat();
            $this->events->record('job.log', $context->nodeId, $context->task->id, $context->runId, [
                'message' => "SlowJob heartbeat {$i}/15",
                'progress_seconds' => $i * 5,
            ]);
        }

        $this->events->record('job.log', $context->nodeId, $context->task->id, $context->runId, [
            'message' => 'SlowJob completed',
        ]);
        $this->logger->info('demo.slow_job.completed', $this->payload($context));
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
