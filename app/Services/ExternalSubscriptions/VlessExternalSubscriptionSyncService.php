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
use Illuminate\Support\Facades\Http;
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
    ) {}

    /**
     * @return array{full: array<int, array<string, mixed>>, filtered: array<int, array<string, mixed>>}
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
     * @return array{full: array<int, array<string, mixed>>, filtered: array<int, array<string, mixed>>}
     */
    private function collectConfigs(
        string $type,
        ExternalSubscriptionSourceFormat $sourceFormat,
        string $sourceUrl,
        ?string $filterPattern,
        ?string $exceptPattern,
    ): array {
        $resolvedSourceUrl = $this->sourceUrlResolver->resolve($sourceUrl, $sourceFormat);

        $lines = match ($type) {
            VlessExternalSubscription::TYPE_SUBSCRIPTION => $this->parseSubscriptionConfigs($resolvedSourceUrl),
            VlessExternalSubscription::TYPE_DIRECT => [['url' => trim($resolvedSourceUrl), 'json' => null]],
            default => throw new RuntimeException('Неизвестный тип внешней подписки.'),
        };

        $full = collect($lines)
            ->map(fn (array $line, int $index) => $this->mapLine(
                (string) $line['url'],
                $index,
                is_array($line['json'] ?? null) ? $line['json'] : null,
            ))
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
        ];
    }

    /**
     * @return array<int, array{url: string, json: array<string, mixed>|null}>
     */
    private function parseSubscriptionConfigs(string $url): array
    {
        $response = Http::withHeaders(ExternalSubscriptionPullHeaders::HEADERS)
            ->timeout(20)
            ->get(ExternalSubscriptionPullHeaders::urlWithHwid($url));

        if (! $response->successful()) {
            throw new RuntimeException('Не удалось загрузить внешнюю подписку.');
        }

        $body = trim((string) $response->body());

        if ($body === '') {
            return [];
        }

        $decoded = base64_decode(preg_replace('/\s+/', '', $body) ?: '', true);
        $content = $decoded !== false && $this->containsSupportedSubscriptionContent($decoded)
            ? $decoded
            : $body;

        $jsonConfigs = $this->parseJsonProfiles($content);

        if ($jsonConfigs !== []) {
            return $jsonConfigs;
        }

        return collect(preg_split('/\r\n|\r|\n/', $content) ?: [])
            ->map(fn (string $line) => trim($line))
            ->filter(fn (string $line) => $line !== '' && $this->isSupportedSubscriptionLink($line))
            ->map(fn (string $line) => ['url' => $line, 'json' => null])
            ->values()
            ->all();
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

    private function containsSupportedConfig(string $content): bool
    {
        return collect(preg_split('/\r\n|\r|\n/', $content) ?: [])
            ->contains(fn (string $line) => $this->isSupportedSubscriptionLink(trim($line)));
    }

    private function containsSupportedSubscriptionContent(string $content): bool
    {
        return $this->containsSupportedConfig($content) || $this->parseJsonProfiles($content) !== [];
    }

    /**
     * @return array<int, array{url: string, json: array<string, mixed>|null}>
     */
    private function parseJsonProfiles(string $content): array
    {
        try {
            $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            report($exception);

            return [];
        }

        if (! is_array($decoded)) {
            return [];
        }

        $profiles = array_is_list($decoded) ? $decoded : [$decoded];

        return collect($profiles)
            ->map(function (mixed $profile): ?array {
                if (! is_array($profile)) {
                    return null;
                }

                $uri = $this->buildUriFromJsonProfile($profile);

                if (! is_string($uri) || $uri === '') {
                    return null;
                }

                return [
                    'url' => $uri,
                    'json' => $profile,
                ];
            })
            ->filter()
            ->values()
            ->all();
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
