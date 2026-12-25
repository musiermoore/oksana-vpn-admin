<?php

declare(strict_types=1);

namespace App\Services\Geodata;

final class OksanaGeodataPreset
{
    public const NAME = 'Oksana Universal';

    public static function definition(): array
    {
        $categories = [];
        foreach (glob(resource_path('geodata/*.txt')) ?: [] as $path) {
            $name = pathinfo($path, PATHINFO_FILENAME);
            $isIp = str_ends_with($name, '-ip');
            $categories[] = [
                'kind' => $isIp ? 'geoip' : 'geosite',
                'name' => $isIp ? substr($name, 0, -3) : $name,
                'rules' => file_get_contents($path),
            ];
        }

        return [
            'name' => self::NAME,
            'description' => 'Соцсети, ИИ, разработка и медиа; отдельно прямой доступ для конфигураций с почти полным VPN.',
            'sources' => [
                ['key' => 'roscom-site', 'categories' => ''],
                ['key' => 'roscom-ip', 'categories' => ''],
                ['key' => 'community-site', 'categories' => 'discord, instagram, facebook, google, google-play, github, openai, telegram, youtube, netflix, spotify, whatsapp, twitter'],
                ['key' => 'community-ip', 'categories' => 'ru'],
            ],
            'categories' => $categories,
            'auto_update' => false,
        ];
    }
}
