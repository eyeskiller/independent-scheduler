<?php

declare(strict_types=1);

namespace Scheduler\Services;

use Scheduler\Contracts\JobHeartbeatInterface;

final class NullJobHeartbeat implements JobHeartbeatInterface
{
    public function heartbeat(): void {}
}
