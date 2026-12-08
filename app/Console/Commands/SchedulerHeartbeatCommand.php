<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Scheduler\Infrastructure\Persistence\SchedulerEventRepository;

class SchedulerHeartbeatCommand extends Command
{
    protected $signature = 'scheduler:heartbeat';
    protected $description = 'Report node heartbeat for the distributed scheduler dashboard';

    public function handle(SchedulerEventRepository $events): int
    {
        $nodeId = (string) config('scheduler.node_id');
        $now = now('UTC');

        try {
            DB::table('scheduler_nodes')->updateOrInsert(
                ['node_id' => $nodeId],
                [
                    'last_heartbeat_at' => $now,
                    'app_version' => config('app.version', 'dev'),
                    'hostname' => gethostname() ?: null,
                    'meta' => json_encode([
                        'pid' => getmypid(),
                        'php' => PHP_VERSION,
                        'sapi' => PHP_SAPI,
                    ]),
                    'updated_at' => now(),
                    'created_at' => now(),
                ]
            );

            $events->record('node.heartbeat', $nodeId, null, null, [
                'at' => $now->format(DATE_ATOM),
                'hostname' => gethostname() ?: null,
            ]);

            $this->line("heartbeat {$nodeId} {$now->toIso8601String()}");
            return self::SUCCESS;
        } catch (\Throwable $e) {
            Log::error('scheduler.heartbeat_failed', ['node_id' => $nodeId, 'error' => $e->getMessage()]);
            $this->error($e->getMessage());
            return self::FAILURE;
        }
    }
}
