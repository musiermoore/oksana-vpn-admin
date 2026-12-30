<?php

declare(strict_types=1);

namespace App\DTOs\Subscription;

class SubscriptionBuildResult
{
    public function __construct(
        public readonly string $content,
        public readonly string $contentType,
        public readonly string $fileExtension,
        /** @var list<string> */
        public readonly array $warnings = [],
        public readonly ?string $incyRouting = null,
        /** @var list<list<int>> Internal provenance, aligned with emitted profiles. */
        public readonly array $externalSubscriptionIdsByProfile = [],
    ) {}
}
