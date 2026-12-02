<?php

declare(strict_types=1);

namespace App\DTOs\XrayRouting;

use App\DTOs\Data;

class XraySiteRoutingData extends Data
{
    /** @param list<array<string, mixed>> $rules */
    public function __construct(
        public string $name,
        public bool $isActive,
        public array $rules,
    ) {}
}
