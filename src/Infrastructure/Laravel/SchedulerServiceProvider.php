<?php

declare(strict_types=1);

namespace Scheduler\Infrastructure\Laravel;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Scheduler\Contracts\JobResolverInterface;
use Scheduler\Contracts\MutexInterface;
use Scheduler\Contracts\ScheduledRunStoreInterface;
use Scheduler\Contracts\SchedulerEventStoreInterface;
use Scheduler\Contracts\SchedulerInterface;
use Scheduler\Infrastructure\Persistence\SchedulerEventRepository;
use Scheduler\Infrastructure\Persistence\SchedulerRunRepository;
use Scheduler\Services\ScheduledJobRunner;
use Scheduler\Services\TaskRegistry;

final class SchedulerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SchedulerRunRepository::class);
        $this->app->singleton(SchedulerEventRepository::class);
        $this->app->singleton(TaskRegistry::class);
        $this->app->singleton(ScheduledRunStoreInterface::class, fn (Container $app) => $app->make(SchedulerRunRepository::class));
        $this->app->singleton(SchedulerEventStoreInterface::class, fn (Container $app) => $app->make(SchedulerEventRepository::class));
        $this->app->singleton(JobResolverInterface::class, fn (Container $app) => new LaravelJobResolver($app));

        $this->app->singleton(MutexInterface::class, function (Container $app): MutexInterface {
            $redis = $app->make('redis')->connection(config('scheduler.redis_connection', 'default'));

            return new LaravelRedisMutex(
                redis: $redis,
                logger: Log::channel(config('scheduler.log_channel')),
                prefix: (string) config('scheduler.lock_prefix', 'scheduler:'),
                nodeId: (string) config('scheduler.node_id', gethostname() ?: 'node'),
            );
        });

        $this->app->singleton(ScheduledJobRunner::class, function (Container $app): ScheduledJobRunner {
            return new ScheduledJobRunner(
                mutex: $app->make(MutexInterface::class),
                runs: $app->make(ScheduledRunStoreInterface::class),
                events: $app->make(SchedulerEventStoreInterface::class),
                jobResolver: $app->make(JobResolverInterface::class),
                logger: Log::channel(config('scheduler.log_channel')),
                nodeId: (string) config('scheduler.node_id', gethostname() ?: 'node'),
                slotTtlSeconds: (int) config('scheduler.slot_ttl_seconds', 120),
            );
        });

        $this->app->singleton(SchedulerInterface::class, function (Container $app): SchedulerInterface {
            return new LaravelScheduler(
                schedule: $app->make(Schedule::class),
                defaultTimezone: (string) config('scheduler.timezone', 'UTC'),
            );
        });
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../../../config/scheduler.php' => config_path('scheduler.php'),
        ], 'scheduler-config');
    }
}
