<?php

declare(strict_types=1);

namespace App\Services\Subscriptions;

use App\Models\VlessExternalSubscriptionConfig;
use App\Models\XrayInbound;

final class ConfigurationConnectionLabels
{
    /** Only known protocol/transport/security values are emitted; never copy arbitrary source strings. */
    private const PROTOCOLS = [
        'vless' => 'VLESS', 'vmess' => 'VMess', 'trojan' => 'Trojan', 'shadowsocks' => 'Shadowsocks',
        'wireguard' => 'WireGuard', 'amneziawg' => 'AmneziaWG', 'hysteria2' => 'Hysteria2', 'hysteria' => 'Hysteria',
        'socks' => 'SOCKS', 'http' => 'HTTP', 'ssh' => 'SSH', 'tuic' => 'TUIC', 'mieru' => 'Mieru',
    ];

    private const SECURITY = ['reality' => 'Reality', 'tls' => 'TLS', 'xtls' => 'XTLS'];

    private const TRANSPORTS = [
        'tcp' => 'TCP', 'raw' => 'TCP', 'udp' => 'UDP', 'xhttp' => 'XHTTP', 'splithttp' => 'XHTTP',
        'ws' => 'WebSocket', 'websocket' => 'WebSocket', 'grpc' => 'gRPC', 'http' => 'HTTP/2', 'h2' => 'HTTP/2',
        'httpupgrade' => 'HTTPUpgrade', 'kcp' => 'mKCP', 'mkcp' => 'mKCP', 'quic' => 'QUIC',
    ];

    /** @return list<string> */
    public static function forInbound(XrayInbound $inbound): array
    {
        $params = $inbound->params ?? [];
        $stream = self::jsonObject($params['streamSettings'] ?? $params['stream_settings'] ?? null);
        $settings = self::jsonObject($params['settings'] ?? null);

        return self::forConnection(
            $params['protocol'] ?? null,
            $stream['security'] ?? $params['security'] ?? null,
            $stream['network'] ?? $params['type'] ?? null,
            $settings,
        );
    }

    /** @return list<string> */
    public static function forInbounds(iterable $inbounds): array
    {
        return self::unique(collect($inbounds)->flatMap(self::forInbound(...))->all());
    }

    /** @return list<string> */
    public static function forJsonProfile(array $profile): array
    {
        return self::unique(collect($profile['outbounds'] ?? [])->filter(static fn (mixed $outbound): bool => is_array($outbound))
            ->flatMap(fn (array $outbound): array => self::forOutbound($outbound))->all());
    }

    /** @return list<string> */
    private static function forOutbound(array $outbound): array
    {
        $stream = self::jsonObject($outbound['streamSettings'] ?? null);

        return self::forConnection(
            $outbound['protocol'] ?? null,
            $stream['security'] ?? null,
            $stream['network'] ?? null,
            self::jsonObject($outbound['settings'] ?? null),
        );
    }

    /** @return list<string> */
    public static function forUri(string $uri, ?string $fallbackProtocol = null): array
    {
        $scheme = strstr($uri, '://', true);
        $protocol = ConfigurationProtocol::normalize(is_string($scheme) ? $scheme : ($fallbackProtocol ?? ''));
        if ($protocol === 'vmess') {
            return self::forVmessUri($uri);
        }

        $parts = parse_url($uri);
        parse_str(is_array($parts) ? (string) ($parts['query'] ?? '') : '', $query);
        $network = match ($protocol) {
            'vless', 'trojan' => $query['type'] ?? 'tcp',
            'wireguard', 'amneziawg' => 'udp',
            'hysteria', 'hysteria2' => 'quic',
            default => $query['type'] ?? null,
        };

        return self::forConnection($protocol, $query['security'] ?? null, $network);
    }

    /** @return list<string> */
    private static function forVmessUri(string $uri): array
    {
        $payload = explode('#', substr($uri, strlen('vmess://')), 2)[0];
        $decoded = base64_decode(strtr($payload, '-_', '+/'), true);
        $profile = self::jsonObject($decoded);

        return self::forConnection('vmess', $profile['tls'] ?? null, $profile['net'] ?? null);
    }

    /** @return array{connection_labels: list<string>, uri_connection_labels: list<string>} */
    public static function forExternalConfig(VlessExternalSubscriptionConfig $config): array
    {
        $uri = self::forUri((string) $config->url, (string) $config->protocol);

        return [
            'connection_labels' => is_array($config->json) ? self::forJsonProfile($config->json) : $uri,
            'uri_connection_labels' => $uri,
        ];
    }

    /** @return list<string> */
    private static function forConnection(mixed $protocol, mixed $security, mixed $transport, array $settings = []): array
    {
        $identifier = ConfigurationProtocol::normalize(self::identifier($protocol));
        if ($identifier === 'wireguard' && ! empty($settings['amnezia'])) {
            $identifier = 'amneziawg';
        }
        $label = self::PROTOCOLS[$identifier] ?? null;
        if ($label === null) {
            return [];
        }

        $parts = [$label, self::SECURITY[self::identifier($security)] ?? null, self::TRANSPORTS[self::identifier($transport)] ?? null];

        return [implode(' · ', array_filter($parts))];
    }

    private static function identifier(mixed $value): string
    {
        return is_string($value) ? strtolower(trim($value)) : '';
    }

    private static function jsonObject(mixed $value): array
    {
        $decoded = is_string($value) ? json_decode($value, true) : $value;

        return is_array($decoded) ? $decoded : [];
    }

    /** @return list<string> */
    private static function unique(array $labels): array
    {
        return array_values(array_unique($labels));
    }
}
