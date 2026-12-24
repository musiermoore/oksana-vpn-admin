<?php

declare(strict_types=1);

namespace App\Services\Subscriptions;

use App\DTOs\Subscription\NormalizedNode;

final class ConfigurationProtocol
{
    public const UTILITY = ['freedom', 'blackhole', 'dns', 'loopback'];

    public static function normalize(string $protocol): string
    {
        return match ($protocol = strtolower(trim($protocol))) {
            'ss' => 'shadowsocks',
            'hy2' => 'hysteria2',
            'awg', 'amnezia-wg' => 'amneziawg',
            'socks5' => 'socks',
            default => $protocol,
        };
    }

    /** @return list<string> */
    public static function forNode(NormalizedNode $node, string $format = 'json'): array
    {
        if ($format === 'json' && is_array($node->meta['json_profile'] ?? null)) {
            return self::forJsonProfile($node->meta['json_profile']);
        }

        return [self::normalize($node->protocol)];
    }

    /** @return list<string> */
    public static function forJsonProfile(array $profile): array
    {
        $protocols = [];
        foreach ($profile['outbounds'] ?? [] as $outbound) {
            if (! is_array($outbound) || ! is_string($outbound['protocol'] ?? null)) {
                continue;
            }

            $protocol = self::normalize($outbound['protocol']);
            if ($protocol === 'wireguard' && ! empty($outbound['settings']['amnezia'])) {
                $protocol = 'amneziawg';
            }
            if ($protocol !== '' && ! in_array($protocol, self::UTILITY, true)) {
                $protocols[] = $protocol;
            }
        }

        return array_values(array_unique($protocols));
    }

    /** A mixed profile must match every protocol, not just its first outbound. */
    public static function matches(array $actual, array $allowed): bool
    {
        return $allowed === [] || ($actual !== [] && array_diff($actual, $allowed) === []);
    }
}
