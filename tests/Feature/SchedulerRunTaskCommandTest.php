<?php

namespace Tests\Feature;

use Scheduler\Contracts\JobResolverInterface;
use Scheduler\Contracts\MutexInterface;
use Scheduler\Contracts\ScheduledJobInterface;
use Scheduler\Contracts\ScheduledRunStoreInterface;
use Scheduler\Contracts\SchedulerEventStoreInterface;
use Scheduler\DTO\JobExecutionContext;
use Scheduler\DTO\MutexLease;
use Scheduler\DTO\ScheduledRun;
use Scheduler\Services\ScheduledJobRunner;
use Tests\TestCase;

final class SchedulerRunTaskCommandTest extends TestCase
{
    public function test_due_option_is_normalized_to_utc_minute_for_slot_deduplication(): void
    {
        $events = new CommandTestEventStore;
        $this->app->instance(MutexInterface::class, new CommandTestMutex);
        $this->app->instance(ScheduledRunStoreInterface::class, new CommandTestRunStore);
        $this->app->instance(SchedulerEventStoreInterface::class, $events);
        $this->app->instance(JobResolverInterface::class, new CommandTestJobResolver);
        $this->app->forgetInstance(ScheduledJobRunner::class);

        $this->artisan('scheduler:run-task', [
            'task' => 'fast-job',
            '--due' => '2026-12-08T12:34:56+02:00',
        ])->assertExitCode(0);

        $dueEvent = array_values(array_filter(
            $events->records,
            static fn (array $record): bool => $record['type'] === 'task.due',
        ))[0] ?? null;

        $this->assertNotNull($dueEvent);
        $this->assertSame('2026-12-08T10:34:00+00:00', $dueEvent['metadata']['due_at_utc']);
        $this->assertSame('202612081034', $dueEvent['metadata']['scheduled_slot']);
    }
}

final class CommandTestEventStore implements SchedulerEventStoreInterface
{
    /** @var list<array{type:string,nodeId:string,taskId:?string,runId:?string,metadata:array<string,mixed>}> */
    public array $records = [];

    public function record(string $type, string $nodeId, ?string $taskId = null, ?string $runId = null, array $metadata = []): void
    {
        $this->records[] = compact('type', 'nodeId', 'taskId', 'runId', 'metadata');
    }
}

final class CommandTestRunStore implements ScheduledRunStoreInterface
{
    public function create(ScheduledRun $run): void {}

    public function finish(string $runId, string $status, ?int $durationMs, ?string $errorClass = null, ?string $errorMessage = null, array $metadata = []): void {}
}

final class CommandTestMutex implements MutexInterface
{
    public function acquire(string $key, int $ttlSeconds): ?MutexLease
    {
        $now = time();

        return new MutexLease($key, 'command-test-token', $ttlSeconds, $now, $now + $ttlSeconds, 'test-node');
    }

    public function release(MutexLease $lease): bool
    {
        return true;
    }

    public function refresh(MutexLease $lease, int $ttlSeconds): ?MutexLease
    {
        $now = time();

        return new MutexLease($lease->key, $lease->token, $ttlSeconds, $lease->acquiredAt, $now + $ttlSeconds, $lease->nodeId);
    }
}

final class CommandTestJobResolver implements JobResolverInterface
{
    public function resolve(string $jobClass): ScheduledJobInterface
    {
        return new CommandTestJob;
    }
}

final class CommandTestJob implements ScheduledJobInterface
{
    public function handle(JobExecutionContext $context): void {}
}
