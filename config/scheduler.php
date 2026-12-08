<?php

declare(strict_types=1);

return [
    'node_id' => env('APP_NODE_ID', env('HOSTNAME', gethostname() ?: 'node')),
    'timezone' => env('SCHEDULER_TIMEZONE', 'UTC'),
    'lock_prefix' => env('SCHEDULER_LOCK_PREFIX', 'scheduler:'),
    'redis_connection' => env('SCHEDULER_REDIS_CONNECTION', 'default'),
    'log_channel' => env('SCHEDULER_LOG_CHANNEL', 'stack'),
    'heartbeat_seconds' => (int) env('SCHEDULER_HEARTBEAT_SECONDS', 10),
    'heartbeat_stale_after' => (int) env('SCHEDULER_HEARTBEAT_STALE_AFTER', 30),
    'heartbeat_offline_after' => (int) env('SCHEDULER_HEARTBEAT_OFFLINE_AFTER', 90),
    'slot_ttl_seconds' => (int) env('SCHEDULER_SLOT_TTL_SECONDS', 120),
];
