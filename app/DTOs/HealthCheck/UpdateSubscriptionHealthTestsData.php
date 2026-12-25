<?php

declare(strict_types=1);

namespace App\DTOs\HealthCheck;

use App\DTOs\Data;

final class UpdateSubscriptionHealthTestsData extends Data
{
    public function __construct(
        public ?array $tests = null,
        public ?string $profileKey = null,
        public bool $inherit = false,
    ) {}
}
