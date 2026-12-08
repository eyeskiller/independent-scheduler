<?php

declare(strict_types=1);

namespace Scheduler\Infrastructure\Laravel;

use Cron\CronExpression;
use Illuminate\Console\Scheduling\Schedule;
use InvalidArgumentException;
use Scheduler\Contracts\SchedulerInterface;
use Scheduler\DTO\ScheduledTask;

final class LaravelScheduler implements SchedulerInterface
{
    /** @var list<ScheduledTask> */
    private array $tasks = [];

    public function __construct(
        private readonly Schedule $schedule,
        private readonly string $defaultTimezone = 'UTC',
    ) {}

    public function register(ScheduledTask $task): void
    {
        foreach ($this->tasks as $registeredTask) {
            if ($registeredTask->id === $task->id) {
                throw new InvalidArgumentException("Task '{$task->id}' is already registered.");
            }
        }

        // Cron syntax is checked by the adapter that interprets the expression,
        // keeping the shared ScheduledTask DTO independent from this library.
        $cronFields = preg_split('/\s+/', trim($task->cronExpression));
        if (count($cronFields ?: []) !== 5 || ! CronExpression::isValidExpression($task->cronExpression)) {
            throw new InvalidArgumentException("Invalid cron expression '{$task->cronExpression}'.");
        }

        $php = escapeshellarg(PHP_BINARY ?: 'php');
        $artisan = escapeshellarg(base_path('artisan'));
        $taskId = escapeshellarg($task->id);
        // Laravel runs this command as soon as the event is due. Capture that
        // UTC minute in the command shell so process startup delay cannot shift
        // the run into the following slot.
        $dueAt = '--due="$(date -u +%Y-%m-%dT%H:%M:00Z)"';
        $event = $this->schedule->exec(
            $php.' '.$artisan.' scheduler:run-task '.$taskId.' '.$dueAt
        )->runInBackground();

        $event->name($task->id)
            ->cron($task->cronExpression)
            ->timezone($task->timezoneOr($this->defaultTimezone))
            ->description($task->jobClass);

        $this->tasks[] = $task;
    }

    /** @return list<ScheduledTask> */
    public function tasks(): array
    {
        return $this->tasks;
    }
}
