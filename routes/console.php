<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Scheduler\Contracts\SchedulerInterface;
use Scheduler\Infrastructure\Persistence\SchedulerEventRepository;
use Scheduler\Services\TaskRegistry;

app()->afterResolving(Schedule::class, function (Schedule $schedule): void {
    static $registered = false;
    if ($registered) {
        return;
    }
    $registered = true;

    $nodeId = (string) config('scheduler.node_id');

    // Register domain tasks through framework-independent adapter.
    /** @var SchedulerInterface $scheduler */
    $scheduler = app(SchedulerInterface::class);
    /** @var TaskRegistry $registry */
    $registry = app(TaskRegistry::class);
    foreach ($registry->all() as $task) {
        $scheduler->register($task);
    }

    // Per-minute node heartbeat/tick marker. Runs independently on each node.
    $schedule->call(function () use ($nodeId): void {
        $now = now('UTC');
        try {
            /** @var SchedulerEventRepository $events */
            $events = app(SchedulerEventRepository::class);
            $events->record('scheduler.tick_started', $nodeId, null, null, [
                'at' => $now->format(DATE_ATOM),
            ]);

            DB::table('scheduler_nodes')->updateOrInsert(
                ['node_id' => $nodeId],
                [
                    'last_heartbeat_at' => $now,
                    'last_scheduler_tick_at' => $now,
                    'app_version' => config('app.version', 'dev'),
                    'hostname' => gethostname() ?: null,
                    'meta' => json_encode(['pid' => getmypid(), 'php' => PHP_VERSION]),
                    'updated_at' => now(),
                    'created_at' => now(),
                ]
            );

            $events->record('node.heartbeat', $nodeId, null, null, [
                'at' => $now->format(DATE_ATOM),
                'hostname' => gethostname() ?: null,
            ]);
            $events->record('scheduler.tick_finished', $nodeId, null, null, [
                'at' => $now->format(DATE_ATOM),
            ]);
        } catch (\Throwable $e) {
            Log::warning('scheduler.heartbeat_tick_failed', ['error' => $e->getMessage()]);
        }
    })->everyMinute()->name('node:heartbeat-tick')->description('Node heartbeat and scheduler tick marker');
});
