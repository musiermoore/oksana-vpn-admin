<?php

declare(strict_types=1);

namespace App\Services\ExternalSubscriptions;

use App\Enums\ExternalSubscriptionSourceFormat;
use App\Models\User;
use App\Models\VlessExternalSubscription;
use App\Models\VlessExternalSubscriptionConfig;
use App\Services\ExternalSubscriptions\Incy\IncySourceUrlResolver;
use App\Services\Subscriptions\SubscriptionUriParser;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class VlessExternalSubscriptionSyncService
{
    public const PURPOSE_MAIN = 'main';

    public const PURPOSE_WHITELIST = 'whitelist';

    public const PURPOSE_CONNECT_V2 = 'connect-v2';

    public const PURPOSE_CONNECT_FREE = 'connect-free';

    public const PURPOSE_CUSTOM = 'custom';

    public function __construct(
        private readonly SubscriptionUriParser $parser,
        private readonly IncySourceUrlResolver $sourceUrlResolver,
        private readonly ExternalSubscriptionHttpFetcher $fetcher,
    ) {}

    /**
     * @return array{full: array<int, array<string, mixed>>, filtered: array<int, array<string, mixed>>, source: array, skipped: array}
     */
    public function preview(array $attributes): array
    {
        return $this->collectConfigs(
            type: (string) ($attributes['type'] ?? ''),
            sourceFormat: $attributes['source_format'] instanceof ExternalSubscriptionSourceFormat
                ? $attributes['source_format']
                : ExternalSubscriptionSourceFormat::from(
                    (string) ($attributes['source_format'] ?? ExternalSubscriptionSourceFormat::Direct->value)
                ),
            sourceUrl: (string) ($attributes['source_url'] ?? ''),
            filterPattern: $attributes['filter_pattern'] ?? null,
            exceptPattern: $attributes['except_pattern'] ?? null,
            serverId: isset($attributes['fetch_server_id']) ? (int) $attributes['fetch_server_id'] : null,
        );
    }

    public function sync(VlessExternalSubscription $subscription): VlessExternalSubscription
    {
        $result = $this->collectConfigs(
            type: (string) $subscription->type,
            sourceFormat: $subscription->source_format instanceof ExternalSubscriptionSourceFormat
                ? $subscription->source_format
                : ExternalSubscriptionSourceFormat::from(
                    (string) ($subscription->source_format ?: ExternalSubscriptionSourceFormat::Direct->value)
                ),
            sourceUrl: (string) $subscription->source_url,
            filterPattern: $subscription->filter_pattern,
            exceptPattern: $subscription->except_pattern,
            serverId: $subscription->fetch_server_id,
        );

        DB::transaction(function () use ($subscription, $result): void {
            $rows = collect($result['filtered'])
                ->values()
                ->map(fn (array $item, int $index) => [
                    'config_key' => (string) $item['config_key'],
                    'name' => (string) $item['name'],
                    'normalized_name' => (string) $item['normalized_name'],
                    'protocol' => $item['protocol'] ? (string) $item['protocol'] : null,
                    'url' => (string) $item['url'],
                    'json' => $item['json'] ?? null,
                    'sort_order' => $index,
                ]);

            $keepKeys = $rows->pluck('config_key')->all();

            $subscription->configs()
                ->whereNotIn('config_key', $keepKeys === [] ? ['__none__'] : $keepKeys)
                ->delete();

            foreach ($rows as $row) {
                $subscription->configs()->updateOrCreate(
                    ['config_key' => $row['config_key']],
                    $row
                );
            }

            $subscription->forceFill([
                'last_synced_at' => now(),
                'last_sync_error' => null,
            ])->save();
        });

        return $subscription->fresh('configs');
    }

    public function failSync(VlessExternalSubscription $subscription, string $message): void
    {
        $subscription->forceFill([
            'last_sync_error' => Str::limit($message, 2000, ''),
        ])->save();
    }

    public function hasVisibleConfigsForUser(User $user, string $purpose = self::PURPOSE_WHITELIST): bool
    {
        return $this->visibleSubscriptionsQuery($user, $purpose)
            ->whereHas('configs')
            ->exists();
    }

    /**
     * @return array<int, VlessExternalSubscriptionConfig>
     */
    public function getVisibleConfigsForUser(User $user, string $purpose = self::PURPOSE_WHITELIST): array
    {
        return $this->visibleSubscriptionsQuery($user, $purpose)
            ->with(['configs', 'geodata'])
            ->ordered()
            ->get()
            ->flatMap(fn (VlessExternalSubscription $subscription) => $subscription->configs
                ->map(fn (VlessExternalSubscriptionConfig $config) => $config->setRelation('subscription', $subscription)))
            ->values()
            ->all();
    }

    private function visibleSubscriptionsQuery(User $user, string $purpose)
    {
        $query = VlessExternalSubscription::query()
            ->where('is_active', true)
            ->visibleForUser($user)
            ->where(function ($query) use ($user, $purpose): void {
                $query->where('is_free', true);

                if ($user->hasActiveAccess() && $purpose !== self::PURPOSE_CONNECT_FREE) {
                    $query->orWhere('is_free', false);
                }
            });

        if ($purpose === self::PURPOSE_MAIN) {
            $query->where('include_in_main_subscription', true);
        } elseif ($purpose === self::PURPOSE_WHITELIST) {
            $query->where('include_in_whitelist', true);
        } elseif ($purpose === self::PURPOSE_CONNECT_V2) {
            $query->where('include_in_connect_v2', true);
        }

        return $query;
    }

    /**
     * @return array{full: array<int, array<string, mixed>>, filtered: array<int, array<string, mixed>>, source: array, skipped: array}
     */
    private function collectConfigs(
        string $type,
        ExternalSubscriptionSourceFormat $sourceFormat,
        string $sourceUrl,
        ?string $filterPattern,
        ?string $exceptPattern,
        ?int $serverId,
    ): array {
        $resolvedSourceUrl = $this->sourceUrlResolver->resolve($sourceUrl, $sourceFormat, $serverId);

        $diagnostics = new ExternalSubscriptionPullDiagnostics;
        $lines = match ($type) {
            VlessExternalSubscription::TYPE_SUBSCRIPTION => $this->parseSubscriptionConfigs($resolvedSourceUrl, $diagnostics, $serverId),
            VlessExternalSubscription::TYPE_DIRECT => [['url' => trim($resolvedSourceUrl), 'json' => null, 'position' => 1]],
            default => throw new RuntimeException('Неизвестный тип внешней подписки.'),
        };

        $full = collect($lines)
            ->map(fn (array $line, int $index) => $this->mapCandidate($line, $index, $diagnostics))
            ->filter()
            ->values();

        $pattern = $type === VlessExternalSubscription::TYPE_SUBSCRIPTION
            ? trim((string) $filterPattern)
            : '';

        $filtered = $pattern === ''
            ? $full
            : $full->filter(fn (array $item) => ExternalSubscriptionNameFilter::matches(
                (string) $item['name'],
                $pattern,
            ));

        $exclusionPattern = $type === VlessExternalSubscription::TYPE_SUBSCRIPTION
            ? trim((string) $exceptPattern)
            : '';

        if ($exclusionPattern !== '') {
            $filtered = $filtered->reject(fn (array $item) => ExternalSubscriptionNameFilter::matches(
                (string) $item['name'],
                $exclusionPattern,
            ));
        }

        $filtered = $filtered->values();

        return [
            'full' => $full->all(),
            'filtered' => $filtered->all(),
            ...$diagnostics->summary($full->count()),
        ];
    }

    /** @return list<array{url: string, json: array|null, position: int}> */
    private function parseSubscriptionConfigs(string $url, ExternalSubscriptionPullDiagnostics $diagnostics, ?int $serverId): array
    {
        $response = $this->fetcher->get($url, $serverId);

        if ($response->status() === 304) {
            throw new ExternalSubscriptionNotModified;
        }

        if (! $response->successful()) {
            throw new RuntimeException('Не удалось загрузить внешнюю подписку.');
        }

        $diagnostics->httpStatus = $response->status();
        $body = trim((string) $response->body());
        $decoded = base64_decode(preg_replace('/\s+/', '', $body) ?: '', true);
        $base64 = is_string($decoded) && $this->looksLikeSubscriptionContent($decoded);
        $content = $base64 ? trim($decoded) : $body;
        $profiles = json_decode($content, true);
        $diagnostics->format = ($base64 ? 'base64_' : '').(is_array($profiles) ? 'json' : 'uri');

        if (is_array($profiles)) {
            return $this->parseJsonProfiles(str_starts_with($content, '{') ? [$profiles] : $profiles, $diagnostics);
        }

        if (str_starts_with($content, '{') || str_starts_with($content, '[')) {
            $diagnostics->format = ($base64 ? 'base64_' : '').'json';
            $diagnostics->skipJson(null, 1, 'invalid_json');

            return [];
        }

        return $this->parseUriLines($content, $diagnostics);
    }

    private function looksLikeSubscriptionContent(string $content): bool
    {
        return is_array(json_decode($content, true))
            || preg_match('/^[ \t]*[a-z][a-z0-9+.-]*:\/\//im', $content) === 1;
    }

    /** @return list<array{url: string, json: null, position: int}> */
    private function parseUriLines(string $content, ExternalSubscriptionPullDiagnostics $diagnostics): array
    {
        $lines = [];
        $position = 0;
        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $position++;
            if (! $this->isSupportedSubscriptionLink($line)) {
                $diagnostics->skipUri($line, $position, str_contains($line, '://') ? 'unsupported_protocol' : 'invalid_uri');

                continue;
            }
            $lines[] = ['url' => $line, 'json' => null, 'position' => $position];
        }

        return $lines;
    }

    /** @return array<string, mixed>|null */
    private function mapCandidate(array $line, int $index, ExternalSubscriptionPullDiagnostics $diagnostics): ?array
    {
        $json = $line['json'];
        $mapped = $this->mapLine($line['url'], $index, $json);
        if ($mapped === null) {
            if (is_array($json)) {
                $diagnostics->skipJson($json, $line['position'], 'invalid_json_profile');
            } else {
                $diagnostics->skipUri($line['url'], $line['position'], 'invalid_uri');
            }
        }

        return $mapped;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function mapLine(string $line, int $index, ?array $json = null): ?array
    {
        $parsed = $this->parser->parse($line);

        if (! is_array($parsed)) {
            return null;
        }

        $name = trim((string) ($parsed['fragment'] ?? ''));
        $server = trim((string) ($parsed['server'] ?? ''));
        $protocol = trim((string) ($parsed['protocol'] ?? ''));

        if ($name === '') {
            $name = $server !== '' ? $server : strtoupper($protocol ?: 'config').' #'.($index + 1);
        }

        return [
            'config_key' => sha1($line),
            'name' => $name,
            'normalized_name' => mb_strtolower($name),
            'protocol' => $protocol !== '' ? $protocol : null,
            'url' => $line,
            'json' => $json,
        ];
    }

    private function isSupportedSubscriptionLink(string $line): bool
    {
        return in_array(
            $this->parser->detectProtocol($line),
            ['vless', 'trojan', 'shadowsocks', 'hysteria', 'hysteria2'],
            true
        );
    }

    /** @return list<array{url: string, json: array, position: int}> */
    private function parseJsonProfiles(array $profiles, ExternalSubscriptionPullDiagnostics $diagnostics): array
    {
        $lines = [];
        foreach ($profiles as $index => $profile) {
            $position = $index + 1;
            $uri = $this->tryBuildProfileUri($profile);
            if (! is_string($uri) || $uri === '') {
                $diagnostics->skipJson($profile, $position, 'invalid_json_profile');

                continue;
            }
            $lines[] = ['url' => $uri, 'json' => $profile, 'position' => $position];
        }

        return $lines;
    }

    private function tryBuildProfileUri(mixed $profile): ?string
    {
        if (! is_array($profile)) {
            return null;
        }

        try {
            return $this->buildUriFromJsonProfile($profile);
        } catch (\TypeError|\ValueError|\ErrorException) {
            // Ill-typed provider fields are reported as a skipped profile without logging credentials.
            return null;
        }
    }

    private function buildUriFromJsonProfile(array $profile): ?string
    {
        $outbound = collect($profile['outbounds'] ?? [])
            ->first(function (mixed $item): bool {
                if (! is_array($item)) {
                    return false;
                }

                $protocol = mb_strtolower((string) ($item['protocol'] ?? ''));
                $tag = mb_strtolower((string) ($item['tag'] ?? ''));

                return in_array($protocol, ['vless', 'trojan', 'shadowsocks', 'hysteria2', 'hysteria'], true)
                    && ($tag === 'proxy' || $tag === '' || $protocol !== 'freedom');
            });

        if (! is_array($outbound)) {
            return null;
        }

        $remarks = trim((string) ($profile['remarks'] ?? ''));

        return match (mb_strtolower((string) ($outbound['protocol'] ?? ''))) {
            'vless' => $this->buildVlessUriFromOutbound($outbound, $remarks),
            'trojan' => $this->buildTrojanUriFromOutbound($outbound, $remarks),
            'shadowsocks' => $this->buildShadowsocksUriFromOutbound($outbound, $remarks),
            'hysteria2' => $this->buildHysteria2UriFromOutbound($outbound, $remarks),
            'hysteria' => $this->buildHysteriaUriFromOutbound($outbound, $remarks),
            default => null,
        };
    }

    private function buildVlessUriFromOutbound(array $outbound, string $remarks): ?string
    {
        $server = Arr::first(Arr::get($outbound, 'settings.vnext', []));
        $user = Arr::first(Arr::get($server, 'users', []));

        if (! is_array($server) || ! is_array($user)) {
            return null;
        }

        $stream = is_array($outbound['streamSettings'] ?? null) ? $outbound['streamSettings'] : [];
        $security = mb_strtolower((string) ($stream['security'] ?? 'none'));
        $transport = mb_strtolower((string) ($stream['network'] ?? 'tcp'));
        $tlsSettings = is_array($stream['tlsSettings'] ?? null) ? $stream['tlsSettings'] : [];
        $realitySettings = is_array($stream['realitySettings'] ?? null) ? $stream['realitySettings'] : [];
        $wsSettings = is_array($stream['wsSettings'] ?? null) ? $stream['wsSettings'] : [];
        $grpcSettings = is_array($stream['grpcSettings'] ?? null) ? $stream['grpcSettings'] : [];
        $httpSettings = is_array($stream['httpSettings'] ?? null) ? $stream['httpSettings'] : [];
        $xhttpSettings = is_array($stream['xhttpSettings'] ?? null) ? $stream['xhttpSettings'] : [];

        $params = array_filter([
            'type' => $transport ?: 'tcp',
            'encryption' => (string) ($user['encryption'] ?? 'none'),
            'security' => $security,
            'sni' => (string) ($tlsSettings['serverName'] ?? $realitySettings['serverName'] ?? ''),
            'fp' => (string) ($tlsSettings['fingerprint'] ?? $realitySettings['fingerprint'] ?? ''),
            'alpn' => $this->implodeList($tlsSettings['alpn'] ?? []),
            'pbk' => (string) ($realitySettings['publicKey'] ?? ''),
            'sid' => (string) ($realitySettings['shortId'] ?? ''),
            'spx' => (string) ($realitySettings['spiderX'] ?? ''),
            'host' => (string) (
                $wsSettings['headers']['Host']
                ?? $wsSettings['host']
                ?? $httpSettings['host'][0]
                ?? $httpSettings['host']
                ?? $xhttpSettings['host']
                ?? ''
            ),
            'path' => (string) ($wsSettings['path'] ?? $httpSettings['path'] ?? $xhttpSettings['path'] ?? ''),
            'serviceName' => (string) ($grpcSettings['serviceName'] ?? ''),
            'mode' => (string) ($xhttpSettings['mode'] ?? ''),
            'extra' => $this->normalizeJsonString($xhttpSettings['extra'] ?? null),
            'xPaddingBytes' => isset($xhttpSettings['xPaddingBytes']) ? (string) $xhttpSettings['xPaddingBytes'] : null,
            'flow' => (string) ($user['flow'] ?? ''),
        ], fn (mixed $value) => $value !== null && $value !== '');

        $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $fragment = rawurlencode($remarks);

        return sprintf(
            'vless://%s@%s:%d?%s#%s',
            rawurlencode((string) ($user['id'] ?? '')),
            (string) ($server['address'] ?? ''),
            (int) ($server['port'] ?? 0),
            $query,
            $fragment
        );
    }

    private function buildTrojanUriFromOutbound(array $outbound, string $remarks): ?string
    {
        $server = Arr::first(Arr::get($outbound, 'settings.servers', []));

        if (! is_array($server)) {
            return null;
        }

        $stream = is_array($outbound['streamSettings'] ?? null) ? $outbound['streamSettings'] : [];
        $transport = mb_strtolower((string) ($stream['network'] ?? 'tcp'));
        $security = mb_strtolower((string) ($stream['security'] ?? 'tls'));
        $wsSettings = is_array($stream['wsSettings'] ?? null) ? $stream['wsSettings'] : [];
        $grpcSettings = is_array($stream['grpcSettings'] ?? null) ? $stream['grpcSettings'] : [];
        $tlsSettings = is_array($stream['tlsSettings'] ?? null) ? $stream['tlsSettings'] : [];

        $params = array_filter([
            'security' => $security,
            'type' => $transport,
            'sni' => (string) ($tlsSettings['serverName'] ?? ''),
            'host' => (string) ($wsSettings['headers']['Host'] ?? $wsSettings['host'] ?? ''),
            'path' => (string) ($wsSettings['path'] ?? ''),
            'serviceName' => (string) ($grpcSettings['serviceName'] ?? ''),
        ], fn (mixed $value) => $value !== '');

        return sprintf(
            'trojan://%s@%s:%d?%s#%s',
            rawurlencode((string) ($server['password'] ?? '')),
            (string) ($server['address'] ?? ''),
            (int) ($server['port'] ?? 0),
            http_build_query($params, '', '&', PHP_QUERY_RFC3986),
            rawurlencode($remarks)
        );
    }

    private function buildShadowsocksUriFromOutbound(array $outbound, string $remarks): ?string
    {
        $server = Arr::first(Arr::get($outbound, 'settings.servers', []));

        if (! is_array($server)) {
            return null;
        }

        $credentials = base64_encode(sprintf(
            '%s:%s',
            (string) ($server['method'] ?? ''),
            (string) ($server['password'] ?? '')
        ));

        $plugin = trim((string) ($server['plugin'] ?? ''));
        $query = $plugin !== '' ? '?'.http_build_query(['plugin' => $plugin], '', '&', PHP_QUERY_RFC3986) : '';

        return sprintf(
            'ss://%s@%s:%d%s#%s',
            rtrim(strtr($credentials, '+/', '-_'), '='),
            (string) ($server['address'] ?? ''),
            (int) ($server['port'] ?? 0),
            $query,
            rawurlencode($remarks)
        );
    }

    private function buildHysteria2UriFromOutbound(array $outbound, string $remarks): ?string
    {
        $server = Arr::first(Arr::get($outbound, 'settings.servers', []));

        if (! is_array($server)) {
            return null;
        }

        $params = array_filter([
            'sni' => (string) ($server['sni'] ?? ''),
            'alpn' => $this->implodeList($server['alpn'] ?? []),
            'insecure' => ! empty($server['insecure']) ? '1' : '',
            'obfs' => (string) ($server['obfs'] ?? ''),
            'obfs-password' => (string) ($server['obfs-password'] ?? ''),
        ], fn (mixed $value) => $value !== '');

        return sprintf(
            'hysteria2://%s@%s:%d?%s#%s',
            rawurlencode((string) ($server['password'] ?? '')),
            (string) ($server['address'] ?? ''),
            (int) ($server['port'] ?? 0),
            http_build_query($params, '', '&', PHP_QUERY_RFC3986),
            rawurlencode($remarks)
        );
    }

    private function buildHysteriaUriFromOutbound(array $outbound, string $remarks): ?string
    {
        $server = Arr::first(Arr::get($outbound, 'settings.servers', []));

        if (! is_array($server)) {
            return null;
        }

        $params = array_filter([
            'protocol' => (string) ($server['protocol'] ?? 'udp'),
            'auth' => (string) ($server['auth_str'] ?? $server['auth-str'] ?? $server['password'] ?? ''),
            'peer' => (string) ($server['serverName'] ?? $server['sni'] ?? ''),
            'insecure' => ! empty($server['insecure']) ? '1' : '',
        ], fn (mixed $value) => $value !== '');

        return sprintf(
            'hysteria://%s:%d?%s#%s',
            (string) ($server['address'] ?? ''),
            (int) ($server['port'] ?? 0),
            http_build_query($params, '', '&', PHP_QUERY_RFC3986),
            rawurlencode($remarks)
        );
    }

    private function normalizeJsonString(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $encoded === false ? null : $encoded;
    }

    private function implodeList(mixed $value): string
    {
        if (is_string($value)) {
            return trim($value);
        }

        if (! is_array($value)) {
            return '';
        }

        return collect($value)
            ->filter(fn (mixed $item) => is_scalar($item) && trim((string) $item) !== '')
            ->map(fn (mixed $item) => trim((string) $item))
            ->implode(',');
    }
}
