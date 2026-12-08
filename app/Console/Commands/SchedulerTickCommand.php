<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Scheduler\Services\ScheduledJobRunner;
use Scheduler\Services\TaskRegistry;

class SchedulerTickCommand extends Command
{
    protected $signature = 'scheduler:tick {--task=* : Task id(s) to run}';

    protected $description = 'Manually run selected demo tasks through the distributed runner';

    public function handle(TaskRegistry $registry, ScheduledJobRunner $runner): int
    {
        $this->info('Use `php artisan schedule:run` for real scheduler ticks. This command runs selected tasks immediately through the distributed runner for demo/testing.');
        $ids = (array) $this->option('task');
        $dueAt = now('UTC')->toImmutable();
        $ran = 0;
        foreach ($registry->all() as $task) {
            if ($ids !== [] && ! in_array($task->id, $ids, true)) {
                continue;
            }
            $this->line("Running {$task->id}...");
            $runner->run($task, $dueAt);
            $ran++;
        }
        $this->info("Done. Tasks attempted: {$ran}");

        return self::SUCCESS;
    }
}
