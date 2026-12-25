<?php

declare(strict_types=1);

namespace App\Services;

final class SubscriptionResponseHeaders
{
    private const LINKS = [
        'profile-web-page-url', 'support-url', 'announce-url', 'bot-url', 'telegram-url', 'profile-telegram-url',
        'routing-url',
    ];

    /** @return list<array{name:string,value:string}> */
    public static function defaults(): array
    {
        $headers = [
            'support-url' => config('services.telegram.incy_links.bot'),
            'profile-web-page-url' => config('services.vless.profile_web_page_url'),
            'announce-url' => config('services.telegram.incy_links.chat'),
        ];

        return collect($headers)->filter(fn ($value, $name) => is_string($value) && self::valid($name, $value))
            ->map(fn (string $value, string $name): array => ['name' => $name, 'value' => $value])->values()->all();
    }

    public static function allowed(string $name): bool
    {
        $name = strtolower($name);

        if (in_array($name, ['profile-title', 'profile-update-interval', 'announce', 'routing', ...self::LINKS], true)) {
            return true;
        }

        // Restrict custom metadata to application namespaces. Transport, cache, cookies,
        // redirects, auth and server-computed usage/device quotas must never be overridden.
        return preg_match('/^(?:profile-|hide-|x-profile-|x-oksana-|x-subscription-)[a-z0-9][a-z0-9-]{0,62}$/D', $name) === 1
            && ! in_array($name, ['x-subscription-devices-limit', 'x-subscription-devices-used'], true);
    }

    public static function valid(string $name, string $value): bool
    {
        $name = strtolower($name);
        if (! self::allowed($name) || strlen($value) > 1024 || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            return false;
        }

        if ($value === '') {
            return true;
        }

        if ($name === 'profile-update-interval') {
            return ctype_digit($value) && (int) $value >= 1 && (int) $value <= 168;
        }

        if (in_array($name, self::LINKS, true)) {
            $parts = parse_url($value);

            return filter_var($value, FILTER_VALIDATE_URL) !== false && is_array($parts)
                && in_array(strtolower($parts['scheme'] ?? ''), ['https', 'http'], true)
                && ! isset($parts['user']) && ! isset($parts['pass']);
        }

        return true;
    }

    /** @param list<array{name:string,value:?string}>|null $configured @return array<string,string> */
    public static function values(?array $configured): array
    {
        $result = [];
        foreach ($configured ?? self::defaults() as $row) {
            $name = strtolower(trim((string) ($row['name'] ?? '')));
            $value = trim((string) ($row['value'] ?? ''));
            if ($value === '' || ! self::valid($name, $value)) {
                continue;
            }

            // Clients expect this convention for non-ASCII profile names.
            if ($name === 'profile-title' && preg_match('/[^\x20-\x7e]/', $value) === 1) {
                $value = 'base64:'.base64_encode($value);
            }
            $result[$name] = $value;
        }

        return $result;
    }
}
