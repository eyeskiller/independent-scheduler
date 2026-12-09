<?php

namespace Tests\Unit;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Mockery;
use Scheduler\Contracts\SchedulerInterface;
use Scheduler\DTO\ScheduledTask;
use Scheduler\Infrastructure\Laravel\LaravelScheduler;
use Tests\Support\Contracts\SchedulerAdapterContract;
use Tests\Support\Contracts\SchedulerContractJob;

final class LaravelSchedulerTest extends SchedulerAdapterContract
{
    protected function createScheduler(): SchedulerInterface
    {
        $event = Mockery::mock(Event::class);
        $event->shouldReceive('runInBackground')->andReturnSelf();
        $event->shouldReceive('name')->andReturnSelf();
        $event->shouldReceive('cron')->andReturnSelf();
        $event->shouldReceive('timezone')->andReturnSelf();
        $event->shouldReceive('description')->andReturnSelf();

        $schedule = Mockery::mock(Schedule::class);
        $schedule->shouldReceive('exec')->andReturn($event);

        return new LaravelScheduler($schedule);
    }

    public function test_it_registers_a_background_event_with_cron_timezone_and_due_time(): void
    {
        $event = Mockery::mock(Event::class);
        $event->shouldReceive('runInBackground')->once()->andReturnSelf();
        $event->shouldReceive('name')->once()->with('a')->andReturnSelf();
        $event->shouldReceive('cron')->once()->with('*/5 * * * *')->andReturnSelf();
        $event->shouldReceive('timezone')->once()->with('Europe/Prague')->andReturnSelf();
        $event->shouldReceive('description')->once()->with(SchedulerContractJob::class)->andReturnSelf();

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
            jobClass: SchedulerContractJob::class,
            timezone: 'Europe/Prague',
        );

        $scheduler->register($task);

        $this->assertSame([$task], $scheduler->tasks());
    }
}
