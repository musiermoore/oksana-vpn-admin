<?php

declare(strict_types=1);

namespace App\Enums;

enum ExternalSubscriptionGeodataSource: string
{
    case Source = 'source';
    case Admin = 'admin';
}
