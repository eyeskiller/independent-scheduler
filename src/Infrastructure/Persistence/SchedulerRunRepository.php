<?php

declare(strict_types=1);

namespace Scheduler\Infrastructure\Persistence;

use Illuminate\Support\Facades\DB;
use Scheduler\Contracts\ScheduledRunStoreInterface;
use Scheduler\DTO\ScheduledRun;

class SchedulerRunRepository implements ScheduledRunStoreInterface
{
    public function create(ScheduledRun $run): void
    {
        DB::table('scheduler_runs')->insert([
            'run_id' => $run->runId,
            'task_id' => $run->taskId,
            'job_class' => $run->jobClass,
            'node_id' => $run->nodeId,
            'scheduled_slot' => $run->scheduledSlot,
            'started_at' => $run->startedAtUtc->format('Y-m-d H:i:s.u'),
            'finished_at' => $run->finishedAtUtc?->format('Y-m-d H:i:s.u'),
            'duration_ms' => $run->durationMs,
            'status' => $run->status,
            'lock_acquired' => $run->lockAcquired,
            'error_class' => $run->errorClass,
            'error_message' => $run->errorMessage !== null ? mb_substr($run->errorMessage, 0, 1000) : null,
            'metadata' => json_encode($run->metadata, JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function markRunning(string $runId): void
    {
        DB::table('scheduler_runs')->where('run_id', $runId)->update([
            'status' => 'running',
            'updated_at' => now(),
        ]);
    }

    public function finish(string $runId, string $status, ?int $durationMs, ?string $errorClass = null, ?string $errorMessage = null, array $metadata = []): void
    {
        $row = DB::table('scheduler_runs')->where('run_id', $runId)->first();
        $existingMeta = [];
        if ($row && $row->metadata) {
            $decoded = json_decode((string) $row->metadata, true);
            if (is_array($decoded)) {
                $existingMeta = $decoded;
            }
        }
        DB::table('scheduler_runs')->where('run_id', $runId)->update([
            'status' => $status,
            'finished_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            'duration_ms' => $durationMs,
            'error_class' => $errorClass,
            'error_message' => $errorMessage !== null ? mb_substr($errorMessage, 0, 1000) : null,
            'metadata' => json_encode(array_merge($existingMeta, $metadata), JSON_THROW_ON_ERROR),
            'updated_at' => now(),
        ]);
    }

    /** @return array<string, mixed>|null */
    public function latestForTask(string $taskId): ?array
    {
        $row = DB::table('scheduler_runs')->where('task_id', $taskId)->orderByDesc('started_at')->first();

        return $row ? (array) $row : null;
    }
}
