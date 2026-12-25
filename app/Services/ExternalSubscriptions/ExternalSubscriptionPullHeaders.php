<?php

declare(strict_types=1);

namespace App\Services\ExternalSubscriptions;

use GuzzleHttp\Psr7\Query;
use GuzzleHttp\Psr7\Uri;

class ExternalSubscriptionPullHeaders
{
    public const HEADERS = [
        'x-device-os' => 'macOS (Designed for iPad)',
        'x-hwid' => 'FDF6AEBA-F2D1-1427-A187-825EBAB56056',
        'x-device-locale' => 'en_LV',
        'Accept-Language' => 'en-LV',
        'If-None-Match' => 'W/"7805-jXI7vHC79N5frXCAjaIn8gZ4Cz4"',
        'Accept' => '*/*',
        'User-Agent' => 'INCY/2.4.5/macos CFNetwork/3896.200.61 Darwin/27.2.0',
        'x-app-version' => '2.4.5',
        'x-ver-os' => '27.2',
        'x-device-model' => 'iPad Pro (12.9-inch) (3rd generation)',
        'x-client' => 'INCY',
    ];

    public static function urlWithHwid(string $url): string
    {
        $uri = new Uri($url);

        if (array_key_exists('hwid', Query::parse($uri->getQuery()))) {
            return $url;
        }

        return (string) Uri::withQueryValue($uri, 'hwid', self::HEADERS['x-hwid']);
    }
}
