<?php

namespace App\Console\Commands;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Console\Command;
use Scheduler\Services\ScheduledJobRunner;
use Scheduler\Services\TaskRegistry;
use Throwable;

class SchedulerRunTaskCommand extends Command
{
    protected $signature = 'scheduler:run-task {task : Task ID} {--due= : Due time in UTC ISO8601}';

    protected $description = 'Run a registered scheduled task through the distributed scheduler runner (internal)';

    public function handle(TaskRegistry $registry, ScheduledJobRunner $runner): int
    {
        $taskId = (string) $this->argument('task');
        $dueOpt = $this->option('due');
        $dueAtUtc = $dueOpt
            ? new DateTimeImmutable((string) $dueOpt, new DateTimeZone('UTC'))
            : new DateTimeImmutable('now', new DateTimeZone('UTC'));
        // Normalize offsets to UTC before reducing precision so every node claims
        // the same real-time slot regardless of its local timezone.
        $dueAtUtc = $dueAtUtc->setTimezone(new DateTimeZone('UTC'));
        $dueAtUtc = $dueAtUtc->setTime((int) $dueAtUtc->format('H'), (int) $dueAtUtc->format('i'), 0);

        foreach ($registry->all() as $task) {
            if ($task->id === $taskId) {
                try {
                    $runner->run($task, $dueAtUtc);
                } catch (Throwable $e) {
                    $this->error(sprintf('Task %s failed (%s).', $taskId, $e::class));

                    return self::FAILURE;
                }

                $this->info("Task {$taskId} handled.");

                return self::SUCCESS;
            }
        }

        $this->error("Task {$taskId} not found.");

        return self::FAILURE;
    }
}
