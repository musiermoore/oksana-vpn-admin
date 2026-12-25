<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\SubscriptionType;
use Illuminate\Validation\Rule;

final class SubscriptionHealthTests
{
    public const DEFAULTS = [
        ['name' => 'Discord', 'url' => 'https://discord.com/', 'expectation' => 'open'],
        ['name' => 'Telegram', 'url' => 'https://telegram.org/', 'expectation' => 'open'],
        ['name' => 'Google', 'url' => 'https://www.google.com/generate_204', 'expectation' => 'open'],
        ['name' => 'ChatGPT', 'url' => 'https://chatgpt.com/', 'expectation' => 'open'],
        ['name' => 'YouTube', 'url' => 'https://www.youtube.com/', 'expectation' => 'open'],
    ];

    public static function forProfile(SubscriptionType $type, string $key): array
    {
        return $type->health_overrides[$key] ?? $type->health_tests ?? self::DEFAULTS;
    }

    public static function rules(string $prefix): array
    {
        return [
            $prefix => ['required', 'array', 'min:1', 'max:6'],
            $prefix.'.*' => ['required', 'array:name,url,expectation'],
            $prefix.'.*.name' => ['required', 'string', 'max:60'],
            $prefix.'.*.url' => ['required', 'url:https', 'max:500', function ($attribute, $value, $fail): void {
                if (! self::validUrl((string) $value)) {
                    $fail('Укажите HTTPS-адрес публичного сайта без логина, пароля и нестандартного порта.');
                }
            }],
            $prefix.'.*.expectation' => ['required', Rule::in(['open', 'blocked', 'direct'])],
        ];
    }

    public static function validUrl(string $url): bool
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ($parts['scheme'] ?? null) !== 'https'
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['port']) && $parts['port'] !== 443) {
            return false;
        }

        $host = strtolower($parts['host'] ?? '');

        return str_contains($host, '.') && ! filter_var($host, FILTER_VALIDATE_IP)
            && preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/D', $host) === 1
            && ! preg_match('/\.(?:local|localhost|internal|test|invalid|lan|home|arpa)$/D', $host);
    }

    public static function isPublicDestination(string $url): bool
    {
        if (! self::validUrl($url)) {
            return false;
        }

        $records = dns_get_record((string) parse_url($url, PHP_URL_HOST), DNS_A | DNS_AAAA);
        $addresses = collect($records ?: [])->map(fn (array $record): ?string => $record['ip'] ?? $record['ipv6'] ?? null)->filter();

        return $addresses->isNotEmpty() && $addresses->every(fn (string $ip): bool =>
            filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false);
    }
}
