<?php

declare(strict_types=1);

namespace Scheduler\Contracts;

use Scheduler\DTO\JobExecutionContext;

interface ScheduledJobInterface
{
    public function handle(JobExecutionContext $context): void;
}
