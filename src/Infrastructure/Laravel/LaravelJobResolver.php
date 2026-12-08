<?php

declare(strict_types=1);

namespace Scheduler\Infrastructure\Laravel;

use Illuminate\Contracts\Container\Container;
use RuntimeException;
use Scheduler\Contracts\JobResolverInterface;
use Scheduler\Contracts\ScheduledJobInterface;

final class LaravelJobResolver implements JobResolverInterface
{
    public function __construct(private readonly Container $container) {}

    public function resolve(string $jobClass): ScheduledJobInterface
    {
        $job = $this->container->make($jobClass);
        if (! $job instanceof ScheduledJobInterface) {
            throw new RuntimeException("{$jobClass} does not implement ScheduledJobInterface");
        }

        return $job;
    }
}
