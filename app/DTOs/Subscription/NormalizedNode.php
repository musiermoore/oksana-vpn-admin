<?php

declare(strict_types=1);

namespace App\DTOs\Subscription;

class NormalizedNode
{
    /**
     * @param  array<string, scalar|array|null>  $meta
     */
    public function __construct(
        public readonly string $id,
        public readonly string $serverName,
        public readonly int $sortGroupOrder,
        public readonly int $sortItemOrder,
        public readonly string $protocol,
        public readonly string $transport,
        public readonly string $uri,
        public readonly int $serverId,
        public readonly int $configId,
        public readonly string $sourceType,
        public readonly string $sortServerName,
        public readonly array $meta = [],
    ) {}

    /** @return list<int> */
    public function externalSubscriptionIds(): array
    {
        return $this->sourceType === 'external_subscription'
            ? [(int) ($this->meta['external_subscription_id'] ?? 0)]
            : [];
    }
}
