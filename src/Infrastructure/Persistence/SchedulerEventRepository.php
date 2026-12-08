<?php

declare(strict_types=1);

namespace Scheduler\Infrastructure\Persistence;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Scheduler\Contracts\SchedulerEventStoreInterface;

class SchedulerEventRepository implements SchedulerEventStoreInterface
{
    /** @param array<string, mixed> $metadata */
    public function record(string $type, string $nodeId, ?string $taskId = null, ?string $runId = null, array $metadata = []): void
    {
        DB::table('scheduler_events')->insert([
            'event_id' => (string) Str::uuid(),
            'occurred_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            'node_id' => $nodeId,
            'task_id' => $taskId,
            'run_id' => $runId,
            'event_type' => $type,
            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
