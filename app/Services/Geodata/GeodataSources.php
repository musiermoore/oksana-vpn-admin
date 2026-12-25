<?php

declare(strict_types=1);

namespace App\Services\Geodata;

use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use RuntimeException;

final class GeodataSources
{
    public const CATALOG = [
        'roscom-site' => ['name' => 'RoscomVPN GeoSite', 'kind' => 'geosite', 'repo' => 'hydraponique/roscomvpn-geosite', 'asset' => 'geosite.dat', 'license' => 'MIT'],
        'roscom-ip' => ['name' => 'RoscomVPN GeoIP', 'kind' => 'geoip', 'repo' => 'hydraponique/roscomvpn-geoip', 'asset' => 'geoip.dat', 'license' => 'Права на распространение не подтверждены'],
        'community-site' => ['name' => 'V2Fly GeoSite', 'kind' => 'geosite', 'repo' => 'v2fly/domain-list-community', 'asset' => 'dlc.dat', 'license' => 'MIT'],
        'community-ip' => ['name' => 'V2Fly GeoIP', 'kind' => 'geoip', 'repo' => 'v2fly/geoip', 'asset' => 'geoip.dat', 'license' => 'CC-BY-SA-4.0; DB-IP Lite CC-BY-4.0; https://db-ip.com/'],
    ];

    private const MAX_BYTES = 32 * 1024 * 1024;

    public function fetch(string $key): array
    {
        $source = self::CATALOG[$key] ?? throw new RuntimeException('Неизвестный источник.');
        $release = Http::acceptJson()->timeout(20)->withOptions(['allow_redirects' => false])
            ->get('https://api.github.com/repos/'.$source['repo'].'/releases/latest');
        if (! $release->successful()) {
            throw new RuntimeException('Не удалось получить релиз '.$source['name'].'.');
        }
        $tag = $release->json('tag_name');
        $assets = collect($release->json('assets', []))->where('name', $source['asset'])->values();
        if (! is_string($tag) || ! preg_match('/^[a-zA-Z0-9._-]{1,128}$/D', $tag) || $assets->count() !== 1) {
            throw new RuntimeException('Некорректный релиз '.$source['name'].'.');
        }
        $asset = $assets->first();
        $digest = $asset['digest'] ?? null;
        $size = $asset['size'] ?? 0;
        if (! is_string($digest) || ! preg_match('/^sha256:[a-f0-9]{64}$/D', $digest)
            || ! is_int($size) || $size < 1 || $size > self::MAX_BYTES) {
            throw new RuntimeException('У источника отсутствует корректная контрольная сумма или размер: '.$source['name'].'.');
        }
        $url = 'https://github.com/'.$source['repo'].'/releases/download/'.$tag.'/'.$source['asset'];
        $bytes = $this->download($url);
        if (strlen($bytes) !== $size || ! hash_equals($digest, 'sha256:'.hash('sha256', $bytes))) {
            throw new RuntimeException('Контрольная сумма не совпала: '.$source['name'].'.');
        }

        return [
            'bytes' => $bytes,
            'metadata' => ['name' => $source['name'], 'repo' => $source['repo'], 'tag' => $tag, 'url' => $url, 'sha256' => substr($digest, 7), 'bytes' => $size, 'license' => $source['license']],
        ];
    }

    private function download(string $url): string
    {
        $response = Http::timeout(45)->withOptions([
            'allow_redirects' => [
                'max' => 3,
                'protocols' => ['https'],
                'on_redirect' => static function (RequestInterface $request, ResponseInterface $response, UriInterface $uri): void {
                    if (! in_array($uri->getHost(), ['github.com', 'release-assets.githubusercontent.com', 'objects.githubusercontent.com'], true)) {
                        throw new RuntimeException('Недопустимый адрес перенаправления источника.');
                    }
                },
            ],
            'progress' => static function (float $total, float $downloaded): void {
                if ($total > self::MAX_BYTES || $downloaded > self::MAX_BYTES) {
                    throw new RuntimeException('Источник превышает ограничение размера.');
                }
            },
        ])->get($url);
        if (! $response->successful()) {
            throw new RuntimeException('Не удалось скачать DAT-файл.');
        }

        return $response->body();
    }
}
