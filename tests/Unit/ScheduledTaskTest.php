<?php

namespace Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Scheduler\DTO\ScheduledTask;
use Scheduler\Jobs\Demo\FastJob;

final class ScheduledTaskTest extends TestCase
{
    public function test_valid_task_can_be_created(): void
    {
        $task = new ScheduledTask(
            id: 'fast-job',
            cronExpression: '* * * * *',
            jobClass: FastJob::class,
            timezone: 'UTC',
            preventOverlapping: true,
            singleExecutionPerSlot: true,
            mutexTtlSeconds: 120,
        );

        $this->assertSame('fast-job', $task->id);
        $this->assertSame('UTC', $task->timezoneOr('Europe/Prague'));
    }

    public function test_invalid_id_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ScheduledTask('Bad ID', '* * * * *', FastJob::class);
    }

    public function test_one_char_id_is_allowed(): void
    {
        $task = new ScheduledTask('a', '* * * * *', FastJob::class);
        $this->assertSame('a', $task->id);
    }

    public function test_120_char_id_is_allowed_and_121_is_rejected(): void
    {
        $id120 = str_repeat('a', 120);
        $task = new ScheduledTask($id120, '* * * * *', FastJob::class);
        $this->assertSame($id120, $task->id);

        $this->expectException(InvalidArgumentException::class);
        new ScheduledTask(str_repeat('a', 121), '* * * * *', FastJob::class);
    }

    public function test_invalid_cron_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ScheduledTask('ok-job', '   ', FastJob::class);
    }

    public function test_invalid_timezone_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ScheduledTask('ok-job', '* * * * *', FastJob::class, timezone: 'Mars/Phobos');
    }

    public function test_invalid_ttl_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ScheduledTask('ok-job', '* * * * *', FastJob::class, mutexTtlSeconds: 1);
    }

    public function test_non_job_class_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ScheduledTask('ok-job', '* * * * *', \stdClass::class);
    }
}
