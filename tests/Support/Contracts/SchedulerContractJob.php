<?php

namespace Tests\Support\Contracts;

use Scheduler\Contracts\ScheduledJobInterface;
use Scheduler\DTO\JobExecutionContext;

final class SchedulerContractJob implements ScheduledJobInterface
{
    public function handle(JobExecutionContext $context): void {}
}
