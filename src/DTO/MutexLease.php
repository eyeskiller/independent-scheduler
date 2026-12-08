<?php

declare(strict_types=1);

namespace Scheduler\DTO;

final readonly class MutexLease
{
    public function __construct(
        public string $key,
        public string $token,
        public int $ttlSeconds,
        public int $acquiredAt,
        public int $expiresAt,
        public string $nodeId,
    ) {
    }

    /** @return array<string, int|string> */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'token' => $this->token,
            'ttl_seconds' => $this->ttlSeconds,
            'acquired_at' => $this->acquiredAt,
            'expires_at' => $this->expiresAt,
            'node_id' => $this->nodeId,
        ];
    }
}
