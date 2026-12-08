<?php

namespace Tests\Unit;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use InvalidArgumentException;
use Mockery;
use Scheduler\Contracts\ScheduledJobInterface;
use Scheduler\DTO\JobExecutionContext;
use Scheduler\DTO\ScheduledTask;
use Scheduler\Infrastructure\Laravel\LaravelScheduler;
use Tests\TestCase;

final class LaravelSchedulerTest extends TestCase
{
    public function test_it_registers_a_background_event_with_cron_timezone_and_due_time(): void
    {
        $event = Mockery::mock(Event::class);
        $event->shouldReceive('runInBackground')->once()->andReturnSelf();
        $event->shouldReceive('name')->once()->with('a')->andReturnSelf();
        $event->shouldReceive('cron')->once()->with('*/5 * * * *')->andReturnSelf();
        $event->shouldReceive('timezone')->once()->with('Europe/Prague')->andReturnSelf();
        $event->shouldReceive('description')->once()->with(FakeScheduledTaskJob::class)->andReturnSelf();

        $schedule = Mockery::mock(Schedule::class);
        $schedule->shouldReceive('exec')
            ->once()
            ->withArgs(function (string $command): bool {
                $this->assertStringContainsString(escapeshellarg(PHP_BINARY), $command);
                $this->assertStringContainsString(escapeshellarg(base_path('artisan')), $command);
                $this->assertStringContainsString("scheduler:run-task 'a'", $command);
                $this->assertStringContainsString('--due="$(date -u +%Y-%m-%dT%H:%M:00Z)"', $command);

                return true;
            })
            ->andReturn($event);

        $scheduler = new LaravelScheduler($schedule);
        $task = new ScheduledTask(
            id: 'a',
            cronExpression: '*/5 * * * *',
            jobClass: FakeScheduledTaskJob::class,
            timezone: 'Europe/Prague',
        );

        $scheduler->register($task);

        $this->assertSame([$task], $scheduler->tasks());
    }

    public function test_cron_syntax_is_validated_by_the_laravel_adapter(): void
    {
        $schedule = Mockery::mock(Schedule::class);
        $schedule->shouldNotReceive('exec');
        $scheduler = new LaravelScheduler($schedule);
        $task = new ScheduledTask('bad-cron', 'not a cron', FakeScheduledTaskJob::class);

        $this->expectException(InvalidArgumentException::class);
        $scheduler->register($task);
    }

    public function test_only_five_field_crontab_expressions_are_accepted(): void
    {
        $schedule = Mockery::mock(Schedule::class);
        $schedule->shouldNotReceive('exec');
        $scheduler = new LaravelScheduler($schedule);
        $task = new ScheduledTask('six-fields', '0 0 0 * * *', FakeScheduledTaskJob::class);

        $this->expectException(InvalidArgumentException::class);
        $scheduler->register($task);
    }

    public function test_duplicate_task_ids_are_rejected(): void
    {
        $event = Mockery::mock(Event::class);
        $event->shouldReceive('runInBackground')->once()->andReturnSelf();
        $event->shouldReceive('name')->once()->andReturnSelf();
        $event->shouldReceive('cron')->once()->andReturnSelf();
        $event->shouldReceive('timezone')->once()->andReturnSelf();
        $event->shouldReceive('description')->once()->andReturnSelf();

        $schedule = Mockery::mock(Schedule::class);
        $schedule->shouldReceive('exec')->once()->andReturn($event);
        $scheduler = new LaravelScheduler($schedule);
        $task = new ScheduledTask('duplicate', '* * * * *', FakeScheduledTaskJob::class);
        $scheduler->register($task);

        $this->expectException(InvalidArgumentException::class);
        $scheduler->register($task);
    }
}

final class FakeScheduledTaskJob implements ScheduledJobInterface
{
    public function handle(JobExecutionContext $context): void {}
}
