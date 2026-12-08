<?php

declare(strict_types=1);

namespace Scheduler\DTO;

use DateTimeZone;
use InvalidArgumentException;
use Scheduler\Contracts\ScheduledJobInterface;

final readonly class ScheduledTask
{
    /**
     * @param  class-string<ScheduledJobInterface>  $jobClass
     */
    public function __construct(
        public string $id,
        public string $cronExpression,
        public string $jobClass,
        public ?string $timezone = null,
        public bool $preventOverlapping = true,
        public bool $singleExecutionPerSlot = true,
        public int $mutexTtlSeconds = 300,
        public bool $enabled = true,
    ) {
        if (! preg_match('/^[a-z0-9][a-z0-9._-]{0,119}$/', $this->id)) {
            throw new InvalidArgumentException("Invalid task id '{$this->id}'.");
        }
        if (trim($this->cronExpression) === '') {
            throw new InvalidArgumentException('Cron expression must not be empty.');
        }
        if ($this->timezone !== null) {
            try {
                new DateTimeZone($this->timezone);
            } catch (\Throwable $e) {
                throw new InvalidArgumentException("Invalid timezone '{$this->timezone}'.", 0, $e);
            }
        }
        if ($this->jobClass === '' || ! class_exists($this->jobClass)) {
            throw new InvalidArgumentException("Job class '{$this->jobClass}' does not exist.");
        }
        if (! is_subclass_of($this->jobClass, ScheduledJobInterface::class)) {
            throw new InvalidArgumentException("Job class '{$this->jobClass}' must implement ScheduledJobInterface.");
        }
        if ($this->mutexTtlSeconds < 5 || $this->mutexTtlSeconds > 86400) {
            throw new InvalidArgumentException('mutexTtlSeconds must be between 5 and 86400.');
        }
    }

    public function timezoneOr(string $default): string
    {
        return $this->timezone ?? $default;
    }
}
