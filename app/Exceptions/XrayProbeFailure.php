<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

final class XrayProbeFailure extends RuntimeException implements ShouldntReport
{
    /** Convert a core rejection into a useful, safe result without copying raw config/logs. */
    public static function rejected(string $output): self
    {
        if (preg_match('/\b(geosite|geoip):([a-z0-9_@.-]{1,100})/i', $output, $matches) === 1) {
            $rule = strtolower($matches[1]).':'.strtolower($matches[2]);
            return new self("Xray отклонил правило {$rule}. Проверьте, что код существует в {$matches[1]}.dat и выбран правильный набор геоданных.");
        }

        $lower = strtolower($output);
        $detail = match (true) {
            str_contains($lower, 'geodata'), str_contains($lower, 'geosite'), str_contains($lower, 'geoip') =>
                'Не удалось прочитать geoip.dat/geosite.dat. Проверьте набор геоданных и правила маршрутизации.',
            str_contains($lower, 'routing') => 'Некорректные правила маршрутизации или балансировки.',
            str_contains($lower, 'outbound') => 'Некорректная настройка исходящего подключения.',
            str_contains($lower, 'inbound') => 'Некорректная настройка входящего подключения.',
            str_contains($lower, 'dns') => 'Некорректные настройки DNS.',
            default => 'Некорректный JSON или неподдерживаемые параметры.',
        };

        return new self('Xray отклонил конфигурацию. '.$detail);
    }
}
