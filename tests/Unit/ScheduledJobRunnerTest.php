<?php

namespace Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Scheduler\Contracts\JobResolverInterface;
use Scheduler\Contracts\MutexInterface;
use Scheduler\Contracts\ScheduledJobInterface;
use Scheduler\Contracts\ScheduledRunStoreInterface;
use Scheduler\Contracts\SchedulerEventStoreInterface;
use Scheduler\DTO\JobExecutionContext;
use Scheduler\DTO\MutexLease;
use Scheduler\DTO\ScheduledRun;
use Scheduler\DTO\ScheduledTask;
use Scheduler\Exceptions\LeaseLostException;
use Scheduler\Services\ScheduledJobRunner;

final class ScheduledJobRunnerTest extends TestCase
{
    public function test_successful_job_records_running_and_success(): void
    {
        $mutex = new InMemoryMutex;
        $runs = new FakeRunRepo;
        $events = new FakeEventRepo;
        $resolver = new FakeJobResolver;
        $resolver->jobs[FakeOkJob::class] = new FakeOkJob;

        $runner = new ScheduledJobRunner($mutex, $runs, $events, $resolver, new NullLogger, 'app-1');
        $task = new ScheduledTask('fast-job', '* * * * *', FakeOkJob::class, mutexTtlSeconds: 60);

        $runner->run($task, new DateTimeImmutable('2026-12-08 10:00:00', new DateTimeZone('UTC')));

        $this->assertCount(1, $runs->created);
        $this->assertSame('running', $runs->created[0]->status);
        $this->assertCount(1, $runs->finished);
        $this->assertSame('success', $runs->finished[0]['status']);
        $this->assertTrue($this->hasEvent($events, 'task.started'));
        $this->assertTrue($this->hasEvent($events, 'task.completed'));
        $this->assertTrue($this->hasEvent($events, 'mutex.released'));
    }

    public function test_failed_job_is_recorded_and_lock_released(): void
    {
        $mutex = new InMemoryMutex;
        $runs = new FakeRunRepo;
        $events = new FakeEventRepo;
        $resolver = new FakeJobResolver;
        $resolver->jobs[FakeFailJob::class] = new FakeFailJob;

        $runner = new ScheduledJobRunner($mutex, $runs, $events, $resolver, new NullLogger, 'app-1');
        $task = new ScheduledTask('failing-job', '* * * * *', FakeFailJob::class, mutexTtlSeconds: 60);

        try {
            $runner->run($task, new DateTimeImmutable('2026-12-08 10:00:00', new DateTimeZone('UTC')));
            $this->fail('Expected the job exception to propagate after recording its failure.');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertSame('failed', $runs->finished[0]['status']);
        $this->assertSame(\RuntimeException::class, $runs->finished[0]['errorClass']);
        $this->assertTrue($this->hasEvent($events, 'task.failed'));
        $this->assertTrue($this->hasEvent($events, 'mutex.released'));
        $this->assertFalse($mutex->isLocked('scheduler:overlap:failing-job'));
    }

    public function test_slot_contention_skips_execution(): void
    {
        $mutex = new InMemoryMutex;
        $mutex->prelock('scheduler:slot:fast-job:202612081000', 'other-node:token');
        $runs = new FakeRunRepo;
        $events = new FakeEventRepo;
        $resolver = new FakeJobResolver;
        $resolver->jobs[FakeOkJob::class] = $job = new FakeOkJob;

        $runner = new ScheduledJobRunner($mutex, $runs, $events, $resolver, new NullLogger, 'app-1');
        $task = new ScheduledTask('fast-job', '* * * * *', FakeOkJob::class, mutexTtlSeconds: 60);

        $runner->run($task, new DateTimeImmutable('2026-12-08 10:00:00', new DateTimeZone('UTC')));

        $this->assertSame(0, $job->calls);
        $this->assertSame('skipped_slot', $runs->created[0]->status);
        $this->assertTrue($this->hasEvent($events, 'mutex.contended'));
        $this->assertTrue($this->hasEvent($events, 'task.skipped'));
    }

    public function test_overlap_contention_skips_execution(): void
    {
        $mutex = new InMemoryMutex;
        $mutex->prelock('scheduler:overlap:slow-job', 'other-node:token');
        $runs = new FakeRunRepo;
        $events = new FakeEventRepo;
        $resolver = new FakeJobResolver;
        $resolver->jobs[FakeOkJob::class] = $job = new FakeOkJob;

        $runner = new ScheduledJobRunner($mutex, $runs, $events, $resolver, new NullLogger, 'app-1');
        $task = new ScheduledTask('slow-job', '* * * * *', FakeOkJob::class, mutexTtlSeconds: 300);

        $runner->run($task, new DateTimeImmutable('2026-12-08 10:00:00', new DateTimeZone('UTC')));

        $this->assertSame(0, $job->calls);
        $this->assertSame('skipped_overlap', $runs->created[0]->status);
    }

    public function test_disabled_task_is_skipped(): void
    {
        $mutex = new InMemoryMutex;
        $runs = new FakeRunRepo;
        $events = new FakeEventRepo;
        $resolver = new FakeJobResolver;
        $resolver->jobs[FakeOkJob::class] = $job = new FakeOkJob;
        $runner = new ScheduledJobRunner($mutex, $runs, $events, $resolver, new NullLogger, 'app-1');
        $task = new ScheduledTask('fast-job', '* * * * *', FakeOkJob::class, mutexTtlSeconds: 60, enabled: false);

        $runner->run($task, new DateTimeImmutable('2026-12-08 10:00:00', new DateTimeZone('UTC')));

        $this->assertSame(0, $job->calls);
        $this->assertSame('skipped_disabled', $runs->created[0]->status);
    }

    public function test_run_store_failure_does_not_leave_overlap_lock_held(): void
    {
        $mutex = new InMemoryMutex;
        $runs = new FakeRunRepo;
        $runs->throwOnCreate = new \RuntimeException('database unavailable');
        $events = new FakeEventRepo;
        $resolver = new FakeJobResolver;
        $resolver->jobs[FakeOkJob::class] = new FakeOkJob;
        $runner = new ScheduledJobRunner($mutex, $runs, $events, $resolver, new NullLogger, 'app-1');
        $task = new ScheduledTask('storage-failure', '* * * * *', FakeOkJob::class, mutexTtlSeconds: 60);

        try {
            $runner->run($task, new DateTimeImmutable('2026-12-08 10:00:00', new DateTimeZone('UTC')));
            $this->fail('Expected the persistence error to propagate.');
        } catch (\RuntimeException $e) {
            $this->assertSame('database unavailable', $e->getMessage());
        }

        $this->assertFalse($mutex->isLocked('scheduler:overlap:storage-failure'));
        $this->assertSame('failed', $runs->finished[0]['status']);
    }

    public function test_finish_failure_still_releases_overlap_lock(): void
    {
        $mutex = new InMemoryMutex;
        $runs = new FakeRunRepo;
        $runs->throwOnFinish = new \RuntimeException('database unavailable');
        $events = new FakeEventRepo;
        $resolver = new FakeJobResolver;
        $resolver->jobs[FakeOkJob::class] = new FakeOkJob;
        $runner = new ScheduledJobRunner($mutex, $runs, $events, $resolver, new NullLogger, 'app-1');
        $task = new ScheduledTask('finish-failure', '* * * * *', FakeOkJob::class, mutexTtlSeconds: 60);

        try {
            $runner->run($task, new DateTimeImmutable('2026-12-08 10:00:00', new DateTimeZone('UTC')));
            $this->fail('Expected run finalization to fail.');
        } catch (\RuntimeException $e) {
            $this->assertSame('database unavailable', $e->getMessage());
        }

        $this->assertFalse($mutex->isLocked('scheduler:overlap:finish-failure'));
    }

    public function test_task_can_refresh_its_overlap_lease_through_context(): void
    {
        $mutex = new InMemoryMutex;
        $runs = new FakeRunRepo;
        $events = new FakeEventRepo;
        $resolver = new FakeJobResolver;
        $resolver->jobs[FakeHeartbeatJob::class] = $job = new FakeHeartbeatJob;
        $runner = new ScheduledJobRunner($mutex, $runs, $events, $resolver, new NullLogger, 'app-1');
        $task = new ScheduledTask('heartbeat-job', '* * * * *', FakeHeartbeatJob::class, mutexTtlSeconds: 60);

        $runner->run($task, new DateTimeImmutable('2026-12-08 10:00:00', new DateTimeZone('UTC')));

        $this->assertTrue($job->heartbeatCalled);
        $this->assertSame([60], $mutex->refreshTtls);
    }

    public function test_lost_lease_fails_the_job(): void
    {
        $mutex = new InMemoryMutex;
        $mutex->loseOnRefresh = true;
        $runs = new FakeRunRepo;
        $events = new FakeEventRepo;
        $resolver = new FakeJobResolver;
        $resolver->jobs[FakeHeartbeatJob::class] = new FakeHeartbeatJob;
        $runner = new ScheduledJobRunner($mutex, $runs, $events, $resolver, new NullLogger, 'app-1');
        $task = new ScheduledTask('lost-lease', '* * * * *', FakeHeartbeatJob::class, mutexTtlSeconds: 60);

        try {
            $runner->run($task, new DateTimeImmutable('2026-12-08 10:00:00', new DateTimeZone('UTC')));
            $this->fail('Expected a lost lease to propagate as a job failure.');
        } catch (LeaseLostException) {
        }

        $this->assertSame('failed', $runs->finished[0]['status']);
        $this->assertSame(LeaseLostException::class, $runs->finished[0]['errorClass']);
        $this->assertFalse($mutex->isLocked('scheduler:overlap:lost-lease'));
    }

    public function test_task_without_locks_records_that_no_lock_was_acquired(): void
    {
        $mutex = new InMemoryMutex;
        $runs = new FakeRunRepo;
        $events = new FakeEventRepo;
        $resolver = new FakeJobResolver;
        $resolver->jobs[FakeOkJob::class] = new FakeOkJob;
        $runner = new ScheduledJobRunner($mutex, $runs, $events, $resolver, new NullLogger, 'app-1');
        $task = new ScheduledTask(
            'no-lock',
            '* * * * *',
            FakeOkJob::class,
            preventOverlapping: false,
            singleExecutionPerSlot: false,
        );

        $runner->run($task, new DateTimeImmutable('2026-12-08 10:00:00', new DateTimeZone('UTC')));

        $this->assertFalse($runs->created[0]->lockAcquired);
        $this->assertSame([], $mutex->acquiredTtls);
    }

    public function test_slot_ttl_comes_from_runner_configuration(): void
    {
        $mutex = new InMemoryMutex;
        $runs = new FakeRunRepo;
        $events = new FakeEventRepo;
        $resolver = new FakeJobResolver;
        $resolver->jobs[FakeOkJob::class] = new FakeOkJob;
        $runner = new ScheduledJobRunner($mutex, $runs, $events, $resolver, new NullLogger, 'app-1', 240);
        $task = new ScheduledTask('custom-slot-ttl', '* * * * *', FakeOkJob::class, preventOverlapping: false);

        $runner->run($task, new DateTimeImmutable('2026-12-08 10:00:00', new DateTimeZone('UTC')));

        $this->assertSame([240], $mutex->acquiredTtls);
    }

    private function hasEvent(FakeEventRepo $events, string $type): bool
    {
        foreach ($events->events as $e) {
            if ($e['type'] === $type) {
                return true;
            }
        }

        return false;
    }
}

final class FakeOkJob implements ScheduledJobInterface
{
    public int $calls = 0;

    public function handle(JobExecutionContext $context): void
    {
        $this->calls++;
    }
}

final class FakeHeartbeatJob implements ScheduledJobInterface
{
    public bool $heartbeatCalled = false;

    public function handle(JobExecutionContext $context): void
    {
        $context->heartbeat->heartbeat();
        $this->heartbeatCalled = true;
    }
}

final class FakeFailJob implements ScheduledJobInterface
{
    public function handle(JobExecutionContext $context): void
    {
        throw new \RuntimeException('boom');
    }
}

final class FakeJobResolver implements JobResolverInterface
{
    /** @var array<class-string<ScheduledJobInterface>, ScheduledJobInterface> */
    public array $jobs = [];

    public function resolve(string $jobClass): ScheduledJobInterface
    {
        return $this->jobs[$jobClass] ?? throw new \RuntimeException("Missing fake job {$jobClass}");
    }
}

final class InMemoryMutex implements MutexInterface
{
    /** @var array<string, string> */
    public array $locks = [];

    /** @var list<int> */
    public array $acquiredTtls = [];

    /** @var list<int> */
    public array $refreshTtls = [];

    public bool $loseOnRefresh = false;

    public function acquire(string $key, int $ttlSeconds): ?MutexLease
    {
        $this->acquiredTtls[] = $ttlSeconds;
        $full = 'scheduler:'.$key;
        if (isset($this->locks[$full])) {
            return null;
        }
        $token = 'token-'.bin2hex(random_bytes(4));
        $this->locks[$full] = $token;

        return new MutexLease($full, $token, $ttlSeconds, time(), time() + $ttlSeconds, 'app-1');
    }

    public function release(MutexLease $lease): bool
    {
        if (($this->locks[$lease->key] ?? null) !== $lease->token) {
            return false;
        }
        unset($this->locks[$lease->key]);

        return true;
    }

    public function refresh(MutexLease $lease, int $ttlSeconds): ?MutexLease
    {
        $this->refreshTtls[] = $ttlSeconds;
        if ($this->loseOnRefresh) {
            return null;
        }
        if (($this->locks[$lease->key] ?? null) !== $lease->token) {
            return null;
        }
        $now = time();

        return new MutexLease($lease->key, $lease->token, $ttlSeconds, $lease->acquiredAt, $now + $ttlSeconds, $lease->nodeId);
    }

    public function prelock(string $key, string $token): void
    {
        $this->locks[$key] = $token;
    }

    public function isLocked(string $key): bool
    {
        return isset($this->locks[$key]);
    }
}

final class FakeRunRepo implements ScheduledRunStoreInterface
{
    /** @var list<ScheduledRun> */
    public array $created = [];

    /** @var list<array<string,mixed>> */
    public array $finished = [];

    public ?\Throwable $throwOnCreate = null;

    public ?\Throwable $throwOnFinish = null;

    public function create(ScheduledRun $run): void
    {
        if ($this->throwOnCreate !== null) {
            throw $this->throwOnCreate;
        }
        $this->created[] = $run;
    }

    public function finish(string $runId, string $status, ?int $durationMs, ?string $errorClass = null, ?string $errorMessage = null, array $metadata = []): void
    {
        if ($this->throwOnFinish !== null) {
            throw $this->throwOnFinish;
        }
        $this->finished[] = compact('runId', 'status', 'durationMs', 'errorClass', 'errorMessage', 'metadata');
    }
}

final class FakeEventRepo implements SchedulerEventStoreInterface
{
    /** @var list<array<string,mixed>> */
    public array $events = [];

    public function record(string $type, string $nodeId, ?string $taskId = null, ?string $runId = null, array $metadata = []): void
    {
        $this->events[] = compact('type', 'nodeId', 'taskId', 'runId', 'metadata');
    }
}
