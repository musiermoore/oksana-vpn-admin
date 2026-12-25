<?php

declare(strict_types=1);

namespace App\Services;

final class SubscriptionHealthExpectation
{
    /** Log is scoped to one HTTP request; only accept an exact destination and a single unambiguous outbound. */
    public static function outboundForHost(string $log, string $host): ?string
    {
        $pattern = '/\baccepted\s+(?:tcp:)?'.preg_quote($host, '/').':443\s+\[[^\]\n]+?\s*(?:->|>>|=>)\s*([^\]\s]+)\]/i';
        preg_match_all($pattern, $log, $matches);
        $tags = array_values(array_unique($matches[1] ?? []));

        return count($tags) === 1 ? $tags[0] : null;
    }

    public static function evaluate(array $test, array $response, array $outbounds): array
    {
        $status = $response['status'] ?? null;
        $tag = $response['outbound'] ?? null;
        $outbound = $tag === null ? null : collect($outbounds)->firstWhere('tag', $tag);
        $open = $status !== null && $status >= 200 && $status < 400;
        $direct = ($outbound['protocol'] ?? null) === 'freedom'
            && empty(data_get($outbound, 'settings.redirect')) && empty($outbound['proxySettings']) && empty(data_get($outbound, 'streamSettings.sockopt.dialerProxy'));
        $blocked = ($outbound['protocol'] ?? null) === 'blackhole';
        $expected = $test['expectation'];

        $ok = ! ($response['invalid'] ?? false) && match ($expected) {
            'open' => $open,
            'direct' => $open && $direct,
            'blocked' => ! $open && ($blocked || in_array($status, [403, 451], true) || $status === null),
            default => false,
        };

        return [
            'name' => $test['name'], 'expectation' => $expected, 'ok' => $ok,
            'status' => $status, 'outbound' => $tag,
            'requires_control' => $expected === 'blocked' && $ok && ! $blocked,
            'error' => $ok ? null : ($response['error'] ?? match ($expected) {
                'direct' => 'Прямой маршрут не подтверждён.',
                'blocked' => 'Сайт доступен или блокировка не подтверждена.',
                default => 'Сайт не открылся.',
            }),
        ];
    }

    public static function summarize(array $results): array
    {
        $positive = collect($results)->contains(fn (array $result): bool => $result['ok'] && $result['expectation'] !== 'blocked');
        foreach ($results as &$result) {
            if ($result['requires_control'] && ! $positive) {
                $result['ok'] = false;
                $result['error'] = 'Нельзя отличить ожидаемую блокировку от отказа туннеля: нет успешной контрольной проверки.';
            }
            unset($result['requires_control']);
        }
        unset($result);

        $passed = collect($results)->where('ok', true)->count();
        $failed = count($results) - $passed;

        return [
            'status' => $failed === 0 && $passed > 0 ? 'healthy' : ($passed > 0 ? 'warning' : 'unhealthy'),
            'results' => $results,
            'error' => $failed ? "Не пройдено тестов: {$failed}." : null,
        ];
    }
}
