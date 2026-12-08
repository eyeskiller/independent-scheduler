<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Scheduler\Services\TaskRegistry;

class SchedulerStatusCommand extends Command
{
    protected $signature = 'scheduler:status';
    protected $description = 'Show scheduler node and task status';

    public function handle(TaskRegistry $registry): int
    {
        $nodeId = (string) config('scheduler.node_id');
        $this->info("Node: {$nodeId}");
        $this->line('Registered tasks:');
        $rows = [];
        foreach ($registry->all() as $task) {
            $last = DB::table('scheduler_runs')->where('task_id', $task->id)->orderByDesc('started_at')->first();
            $rows[] = [
                $task->id,
                $task->jobClass,
                $task->cronExpression,
                $task->timezone ?? 'UTC',
                $task->enabled ? 'yes' : 'no',
                $last->status ?? '-',
                $last->node_id ?? '-',
                $last->started_at ?? '-',
            ];
        }
        $this->table(['ID', 'Job', 'Cron', 'TZ', 'Enabled', 'Last status', 'Last node', 'Last start'], $rows);

        $nodes = DB::table('scheduler_nodes')->orderBy('node_id')->get();
        $this->line('Nodes:');
        $nodeRows = [];
        foreach ($nodes as $n) {
            $nodeRows[] = [$n->node_id, $n->last_heartbeat_at, $n->last_scheduler_tick_at, $n->hostname];
        }
        $this->table(['Node', 'Last heartbeat', 'Last tick', 'Host'], $nodeRows);
        return self::SUCCESS;
    }
}
