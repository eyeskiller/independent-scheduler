<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SchedulerDemoCommand extends Command
{
    protected $signature = 'scheduler:demo';
    protected $description = 'Show recent distributed scheduler activity';

    public function handle(): int
    {
        $this->info('Recent runs:');
        $runs = DB::table('scheduler_runs')->orderByDesc('started_at')->limit(15)->get();
        $this->table(['Task', 'Node', 'Slot', 'Status', 'Duration ms', 'Started'], $runs->map(fn($r) => [
            $r->task_id, $r->node_id, $r->scheduled_slot, $r->status, $r->duration_ms, $r->started_at
        ])->all());

        $this->info('Recent events:');
        $events = DB::table('scheduler_events')->orderByDesc('occurred_at')->limit(20)->get();
        $this->table(['Time', 'Node', 'Type', 'Task', 'Run'], $events->map(fn($e) => [
            $e->occurred_at, $e->node_id, $e->event_type, $e->task_id, substr((string)$e->run_id, 0, 24)
        ])->all());
        return self::SUCCESS;
    }
}
