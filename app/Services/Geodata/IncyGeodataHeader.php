<?php

declare(strict_types=1);

namespace App\Services\Geodata;

use App\Models\User;
use App\Models\XrayJsonSetting;
use App\Models\XrayRoutingGeodata;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

/** A routing profile can select only one pair of DAT files for a subscription. */
final class IncyGeodataHeader
{
    public function __construct(private readonly ManagedGeodataAssetResolver $managed) {}

    /** @param list<mixed> $profiles */
    public function value(array $profiles, Request $request, ?User $user): ?string
    {
        $pair = $this->commonPair($profiles);
        if ($pair === null || ! $this->authorizedPair($pair, $user)) {
            return null;
        }

        return $this->forPair($pair, $request, $user);
    }

    /** @param array<string,string> $pair */
    public function forPair(array $pair, Request $request, ?User $user): ?string
    {
        $routing = [
            'Name' => 'Oksana VPN Geodata',
            'GlobalProxy' => 'true',
            'Geoipurl' => $pair['geoip.dat'],
            'Geositeurl' => $pair['geosite.dat'],
            'UseChunkFiles' => false,
            'LastUpdated' => (string) $this->revision($pair, $request, $user),
        ];
        $value = 'incy://routing/add/'.base64_encode(json_encode($routing, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return strlen($value) <= 4096 ? $value : null;
    }

    /** @return array<string,string>|null */
    public function configuredPair(XrayRoutingGeodata $source): ?array
    {
        if (! $source->is_active || $source->testGrant()->exists()) {
            return null;
        }
        $pair = $this->pair(array_values($source->assets ?? [])) ?? $this->pair([
            ['file' => 'geoip.dat', 'url' => $source->geoip_url],
            ['file' => 'geosite.dat', 'url' => $source->geosite_url],
        ]);
        if ($pair === null) {
            return null;
        }
        foreach ($pair as $file => $url) {
            if ($this->managed->isManaged($url)) {
                try {
                    $this->managed->path($url, $file, null);
                } catch (RuntimeException) {
                    // Missing or unpublished local assets are not selectable.
                    return null;
                }
            }
        }

        return $pair;
    }

    /** @param array<string,string> $pair */
    public function matches(stdClass $profile, array $pair): bool
    {
        return $this->pair($profile->geodata->assets ?? null) === $pair;
    }

    /** @param list<mixed> $profiles @return array<string,string>|null */
    private function commonPair(array $profiles): ?array
    {
        $common = null;
        foreach ($profiles as $profile) {
            if (! $profile instanceof stdClass) {
                return null;
            }
            $assets = $profile->geodata->assets ?? null;
            $references = $this->references($profile);
            if ($references['extension'] || ($references['geo'] && empty($assets))) {
                return null;
            }
            if (empty($assets)) {
                continue;
            }
            $pair = $this->pair($assets);
            if ($pair === null || ($common !== null && $pair !== $common)) {
                return null;
            }
            $common = $pair;
        }

        return $common;
    }

    /** @return array<string,string>|null */
    private function pair(mixed $assets): ?array
    {
        if (! is_array($assets) || count($assets) !== 2) {
            return null;
        }
        $pair = [];
        foreach ($assets as $asset) {
            $file = is_array($asset) ? ($asset['file'] ?? null) : ($asset->file ?? null);
            $url = is_array($asset) ? ($asset['url'] ?? null) : ($asset->url ?? null);
            if (! in_array($file, ['geoip.dat', 'geosite.dat'], true) || isset($pair[$file]) || ! $this->validUrl($url)) {
                return null;
            }
            $pair[$file] = $url;
        }
        ksort($pair);

        return $pair;
    }

    private function validUrl(mixed $url): bool
    {
        if (! is_string($url) || strlen($url) > 1600 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($url);
        $host = strtolower(trim($parts['host'] ?? '', '[]'));
        if (($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
        }

        return str_contains($host, '.') && ! str_ends_with($host, '.local') && ! str_ends_with($host, '.localhost');
    }

    /** @param array<string,string> $pair */
    private function authorizedPair(array $pair, ?User $user): bool
    {
        $managed = array_filter($pair, fn (string $url): bool => $this->managed->isManaged($url));
        if ($managed !== []) {
            foreach ($managed as $file => $url) {
                $this->managed->path($url, $file, $user);
            }
            if (count($managed) === 2) {
                return true;
            }
        }
        // Never activate a profile constructed from arbitrary external subscription JSON.
        if (XrayRoutingGeodata::query()->active()->where('geoip_url', $pair['geoip.dat'])
            ->where('geosite_url', $pair['geosite.dat'])->exists()) {
            return true;
        }
        $global = XrayJsonSetting::query()->latestActive()->first();

        $assets = data_get($global?->geodata, 'assets', []);

        return is_array($assets) && $this->pair(array_values($assets)) === $pair;
    }

    /** @return array{geo:bool,extension:bool} */
    private function references(mixed $value): array
    {
        if (is_string($value)) {
            return ['geo' => preg_match('/(^|,)\s*(geosite|geoip):/i', $value) === 1,
                'extension' => preg_match('/(^|,)\s*(ext|ext-ip|ext-domain):/i', $value) === 1];
        }
        $result = ['geo' => false, 'extension' => false];
        if (is_array($value) || $value instanceof stdClass) {
            foreach ($value as $key => $child) {
                if ($key === 'geodata') {
                    continue;
                }
                foreach ([$this->references($key), $this->references($child)] as $found) {
                    $result['geo'] = $result['geo'] || $found['geo'];
                    $result['extension'] = $result['extension'] || $found['extension'];
                }
            }
        }

        return $result;
    }

    /** @param array<string,string> $pair */
    private function revision(array $pair, Request $request, ?User $user): int
    {
        // Per subscription and account; only hashes are cached, never signed URLs or tokens.
        $key = 'incy-geodata-revision:'.hash('sha256', $request->path().'|'.($user?->id ?? 'public'));
        $hash = hash('sha256', json_encode($pair, JSON_THROW_ON_ERROR));
        $current = Cache::get($key);
        if (is_array($current) && ($current['hash'] ?? null) === $hash) {
            return (int) $current['timestamp'];
        }
        $timestamp = max(now()->timestamp, (int) ($current['timestamp'] ?? 0) + 1);
        Cache::put($key, ['hash' => $hash, 'timestamp' => $timestamp], now()->addDays(90));

        return $timestamp;
    }

    public static function apply(Response $response, ?string $routing): Response
    {
        if ($routing !== null) {
            // A generated INCY header is authoritative; never let a static Happ
            // routing header or competing autorouting source override this pair.
            $response->headers->remove('autorouting');
            $response->headers->set('routing', $routing);
            $response->headers->set('Cache-Control', 'private, no-store');
            $response->headers->set('routing-geo-update-interval', '24');
        }

        return $response;
    }
}
