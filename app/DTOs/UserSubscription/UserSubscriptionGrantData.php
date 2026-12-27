<?php

declare(strict_types=1);

namespace App\DTOs\UserSubscription;

use App\DTOs\Data;

final class UserSubscriptionGrantData extends Data
{
    public function __construct(
        public int $userId,
        public int $days,
    ) {}
}
