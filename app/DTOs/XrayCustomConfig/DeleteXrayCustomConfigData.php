<?php

declare(strict_types=1);

namespace App\DTOs\XrayCustomConfig;

use App\DTOs\Data;

final class DeleteXrayCustomConfigData extends Data
{
    public function __construct(public int $xrayCustomConfigId) {}
}
