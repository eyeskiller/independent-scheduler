<?php

declare(strict_types=1);

namespace Scheduler\Services;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Scheduler\Contracts\JobResolverInterface;
use Scheduler\Contracts\MutexInterface;
use Scheduler\Contracts\ScheduledRunStoreInterface;
use Scheduler\Contracts\SchedulerEventStoreInterface;
use Scheduler\DTO\JobExecutionContext;
use Scheduler\DTO\MutexLease;
use Scheduler\DTO\ScheduledRun;
use Scheduler\DTO\ScheduledTask;
use Throwable;

final class ScheduledJobRunner
{
    private readonly DateTimeZone $utc;

    public function __construct(
        private readonly MutexInterface $mutex,
        private readonly ScheduledRunStoreInterface $runs,
        private readonly SchedulerEventStoreInterface $events,
        private readonly JobResolverInterface $jobResolver,
        private readonly LoggerInterface $logger,
        private readonly string $nodeId,
        private readonly int $slotTtlSeconds = 120,
    ) {
        if ($slotTtlSeconds < 1 || $slotTtlSeconds > 86400) {
            throw new InvalidArgumentException('slotTtlSeconds must be between 1 and 86400.');
        }

        $this->utc = new DateTimeZone('UTC');
    }

    public function run(ScheduledTask $task, DateTimeImmutable $dueAtUtc): void
    {
        $dueAtUtc = $dueAtUtc->setTimezone($this->utc);
        $slot = $this->slotId($dueAtUtc);
        $runId = $this->makeRunId($task, $slot);

        $this->events->record('task.due', $this->nodeId, $task->id, $runId, [
            'scheduled_slot' => $slot,
            'due_at_utc' => $dueAtUtc->format(DATE_ATOM),
        ]);

        if (! $task->enabled) {
            $this->recordSkip($task, $runId, $slot, $dueAtUtc, 'skipped_disabled', 'Task is disabled.');
            $this->events->record('task.skipped', $this->nodeId, $task->id, $runId, [
                'reason' => 'disabled',
                'scheduled_slot' => $slot,
            ]);

            return;
        }

        $slotLease = null;
        if ($task->singleExecutionPerSlot) {
            $slotKey = 'slot:'.$task->id.':'.$slot;
            try {
                $slotLease = $this->mutex->acquire($slotKey, $this->slotTtlSeconds);
            } catch (Throwable $e) {
                $this->recordFailureBeforeStart($task, $runId, $slot, $dueAtUtc, $e, 'slot_lock_error');
                throw $e;
            }

            if ($slotLease === null) {
                $this->recordSkip($task, $runId, $slot, $dueAtUtc, 'skipped_slot', 'Execution slot already claimed by another node.');
                $this->events->record('mutex.contended', $this->nodeId, $task->id, $runId, [
                    'lock_type' => 'slot',
                    'key' => $slotKey,
                    'scheduled_slot' => $slot,
                ]);
                $this->events->record('task.skipped', $this->nodeId, $task->id, $runId, [
                    'reason' => 'slot_claimed',
                    'scheduled_slot' => $slot,
                ]);

                return;
            }
        }

        $overlapLease = null;
        $overlapKey = 'overlap:'.$task->id;
        if ($task->preventOverlapping) {
            try {
                $overlapLease = $this->mutex->acquire($overlapKey, $task->mutexTtlSeconds);
            } catch (Throwable $e) {
                $this->recordFailureBeforeStart($task, $runId, $slot, $dueAtUtc, $e, 'overlap_lock_error');
                throw $e;
            }

            if ($overlapLease === null) {
                $this->recordSkip($task, $runId, $slot, $dueAtUtc, 'skipped_overlap', 'Task is already running on another node.');
                $this->events->record('mutex.contended', $this->nodeId, $task->id, $runId, [
                    'lock_type' => 'overlap',
                    'key' => $overlapKey,
                    'scheduled_slot' => $slot,
                ]);
                $this->events->record('task.skipped', $this->nodeId, $task->id, $runId, [
                    'reason' => 'overlap',
                    'scheduled_slot' => $slot,
                ]);

                return;
            }
        }

        $startedAt = new DateTimeImmutable('now', $this->utc);
        $status = 'success';
        $errorClass = null;
        $errorMessage = null;
        $runCreated = false;

        try {
            if ($slotLease !== null) {
                $this->events->record('mutex.acquired', $this->nodeId, $task->id, $runId, [
                    'lock_type' => 'slot',
                    'key' => $slotLease->key,
                    'expires_at' => $slotLease->expiresAt,
                    'ttl_seconds' => $slotLease->ttlSeconds,
                ]);
            }
            if ($overlapLease !== null) {
                $this->events->record('mutex.acquired', $this->nodeId, $task->id, $runId, [
                    'lock_type' => 'overlap',
                    'key' => $overlapLease->key,
                    'expires_at' => $overlapLease->expiresAt,
                    'ttl_seconds' => $overlapLease->ttlSeconds,
                ]);
            }

            $this->runs->create(new ScheduledRun(
                runId: $runId,
                taskId: $task->id,
                jobClass: $task->jobClass,
                nodeId: $this->nodeId,
                scheduledSlot: $slot,
                startedAtUtc: $startedAt,
                finishedAtUtc: null,
                durationMs: null,
                status: 'running',
                lockAcquired: $slotLease !== null || $overlapLease !== null,
                metadata: [
                    'slot_key' => $slotLease?->key,
                    'overlap_key' => $overlapLease?->key,
                    'due_at_utc' => $dueAtUtc->format(DATE_ATOM),
                ],
            ));
            $runCreated = true;
            $this->events->record('task.started', $this->nodeId, $task->id, $runId, [
                'scheduled_slot' => $slot,
                'job_class' => $task->jobClass,
            ]);

            $heartbeat = $overlapLease === null
                ? new NullJobHeartbeat
                : new MutexLeaseHeartbeat($this->mutex, $overlapLease, $task->mutexTtlSeconds);
            $job = $this->jobResolver->resolve($task->jobClass);
            $job->handle(new JobExecutionContext(
                runId: $runId,
                nodeId: $this->nodeId,
                task: $task,
                scheduledSlot: $slot,
                dueAtUtc: $dueAtUtc,
                startedAtUtc: $startedAt,
                heartbeat: $heartbeat,
            ));

            $this->events->record('task.completed', $this->nodeId, $task->id, $runId, [
                'scheduled_slot' => $slot,
            ]);
        } catch (Throwable $e) {
            $status = 'failed';
            $errorClass = $e::class;
            $errorMessage = $this->sanitizeError($e);
            $this->logger->error('scheduler.task.failed', [
                'task_id' => $task->id,
                'run_id' => $runId,
                'node_id' => $this->nodeId,
                'error_class' => $errorClass,
                'error' => $errorMessage,
            ]);
            $this->events->record('task.failed', $this->nodeId, $task->id, $runId, [
                'scheduled_slot' => $slot,
                'error_class' => $errorClass,
                'error_message' => $errorMessage,
            ]);
            throw $e;
        } finally {
            $finishedAt = new DateTimeImmutable('now', $this->utc);
            $durationMs = (int) round(($finishedAt->format('U.u') - $startedAt->format('U.u')) * 1000);

            try {
                $this->runs->finish($runId, $status, max(0, $durationMs), $errorClass, $errorMessage, [
                    'finished_at_utc' => $finishedAt->format(DATE_ATOM),
                ]);
            } finally {
                if ($overlapLease !== null) {
                    $this->releaseOverlapLease($task, $runId, $overlapLease);
                }
            }
        }
    }

    public function slotId(DateTimeImmutable $dueAtUtc): string
    {
        return $dueAtUtc->setTimezone($this->utc)->format('YmdHi');
    }

    private function releaseOverlapLease(ScheduledTask $task, string $runId, MutexLease $lease): void
    {
        $released = false;
        $error = null;

        try {
            $released = $this->mutex->release($lease);
            if (! $released) {
                $this->logger->warning('scheduler.mutex.release_not_owner', [
                    'task_id' => $task->id,
                    'run_id' => $runId,
                    'key' => $lease->key,
                ]);
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
            $this->logger->error('scheduler.mutex.release_error', [
                'task_id' => $task->id,
                'run_id' => $runId,
                'key' => $lease->key,
                'error' => $error,
            ]);
        }

        try {
            $metadata = [
                'lock_type' => 'overlap',
                'key' => $lease->key,
                'released' => $released,
            ];
            if ($error !== null) {
                $metadata['error'] = $error;
            }
            $this->events->record('mutex.released', $this->nodeId, $task->id, $runId, $metadata);
        } catch (Throwable $e) {
            $this->logger->warning('scheduler.mutex.release_event_error', [
                'task_id' => $task->id,
                'run_id' => $runId,
                'key' => $lease->key,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function makeRunId(ScheduledTask $task, string $slot): string
    {
        return 'run_'.$task->id.'_'.$slot.'_'.substr(bin2hex(random_bytes(6)), 0, 12);
    }

    private function recordSkip(ScheduledTask $task, string $runId, string $slot, DateTimeImmutable $dueAtUtc, string $status, string $reason): void
    {
        $now = new DateTimeImmutable('now', $this->utc);
        $this->runs->create(new ScheduledRun(
            runId: $runId,
            taskId: $task->id,
            jobClass: $task->jobClass,
            nodeId: $this->nodeId,
            scheduledSlot: $slot,
            startedAtUtc: $now,
            finishedAtUtc: $now,
            durationMs: 0,
            status: $status,
            lockAcquired: false,
            metadata: ['reason' => $reason, 'due_at_utc' => $dueAtUtc->format(DATE_ATOM)],
        ));
    }

    private function recordFailureBeforeStart(ScheduledTask $task, string $runId, string $slot, DateTimeImmutable $dueAtUtc, Throwable $e, string $reason): void
    {
        $now = new DateTimeImmutable('now', $this->utc);
        $this->runs->create(new ScheduledRun(
            runId: $runId,
            taskId: $task->id,
            jobClass: $task->jobClass,
            nodeId: $this->nodeId,
            scheduledSlot: $slot,
            startedAtUtc: $now,
            finishedAtUtc: $now,
            durationMs: 0,
            status: 'failed',
            lockAcquired: false,
            errorClass: $e::class,
            errorMessage: $this->sanitizeError($e),
            metadata: ['reason' => $reason, 'due_at_utc' => $dueAtUtc->format(DATE_ATOM)],
        ));
        $this->events->record('task.failed', $this->nodeId, $task->id, $runId, [
            'scheduled_slot' => $slot,
            'reason' => $reason,
            'error_class' => $e::class,
            'error_message' => $this->sanitizeError($e),
        ]);
    }

    private function sanitizeError(Throwable $e): string
    {
        $msg = $e->getMessage();
        $msg = preg_replace('/(password|secret|token|api[_-]?key)\s*=\s*[^\s]+/i', '$1=[redacted]', $msg) ?? $msg;

        return mb_substr($msg, 0, 1000);
    }
}
