<?php

declare(strict_types=1);

namespace App\DTOs\XrayCustomConfig;

use App\DTOs\Data;

final class InboundSettingsData extends Data
{
    public function __construct(
        public bool $isActive,
        public bool $isPublic,
        public bool $isVisibleInConnect,
        public bool $isVisibleInConnectV2,
    ) {}
}
