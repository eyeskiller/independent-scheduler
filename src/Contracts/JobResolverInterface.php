<?php

declare(strict_types=1);

namespace Scheduler\Contracts;

interface JobResolverInterface
{
    /** @param class-string<ScheduledJobInterface> $jobClass */
    public function resolve(string $jobClass): ScheduledJobInterface;
}
