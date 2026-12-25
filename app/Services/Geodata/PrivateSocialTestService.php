<?php

declare(strict_types=1);

namespace App\Services\Geodata;

use App\Models\SubscriptionType;
use App\Models\SubscriptionTypeItem;
use App\Models\User;
use App\Models\XrayCustomConfig;
use App\Models\XrayGeodataTestGrant;
use App\Models\XrayGeodataVersion;
use App\Models\XrayRouting;
use App\Models\XrayRoutingGeodata;
use App\Services\Subscriptions\XrayCustomConfigService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use RuntimeException;

final class PrivateSocialTestService
{
    public const NAME = 'Тест. Соцсети';

    public const SLUG = 'test-social-geodata';

    public function __construct(
        private readonly GeodataBuildFiles $files,
        private readonly XrayCustomConfigService $profiles,
    ) {}

    public function create(XrayCustomConfig $source, User $user, SubscriptionType $type, XrayGeodataVersion $version): XrayCustomConfig
    {
        $this->validate($source, $user, $type, $version);

        return DB::transaction(function () use ($source, $user, $type, $version): XrayCustomConfig {
            if (XrayCustomConfig::query()->where('slug', self::SLUG)->orWhere('name', self::NAME)->exists()) {
                throw new RuntimeException('Тестовый профиль уже существует; ничего не перезаписываю.');
            }

            $profile = $this->copyProfile($source, $user);
            $grant = $this->createGrant($profile, $user, $version);
            $this->setRouting($profile);
            $type->items()->create([
                'source_type' => SubscriptionTypeItem::SOURCE_XRAY_CUSTOM_CONFIG,
                'source_id' => $profile->id,
                'sort_order' => (int) $type->items()->max('sort_order') + 1,
                'is_free' => false,
                'is_enabled' => true,
            ]);
            $profile->forceFill(['is_active' => true])->save();
            $profile->refresh();
            $this->verifyOutput($profile, $user, $grant);

            return $profile;
        });
    }

    private function validate(XrayCustomConfig $source, User $user, SubscriptionType $type, XrayGeodataVersion $version): void
    {
        if (! $source->is_active || $source->output_format !== 'json'
            || $source->outboundGroups()->where('is_active', true)->where('tag', 'social-vpn')->count() !== 1) {
            throw new RuntimeException('Исходная конфигурация должна иметь активную группу social-vpn и формат JSON.');
        }
        if (! $user->hasActiveAccess() || $user->hasDebt() || $user->is_health_check_user) {
            throw new RuntimeException('Тест доступен только обычному пользователю с действующей подпиской.');
        }
        if (! $type->is_active || ! $type->requires_user_token || $type->format !== SubscriptionType::FORMAT_JSON
            || $type->kind === SubscriptionType::KIND_CONNECT_FREE) {
            throw new RuntimeException('Выберите токенную JSON-подписку, не Free.');
        }
        foreach (['geosite' => ['private', 'oksana-all', 'oksana-ipcheck'], 'geoip' => ['private', 'oksana-telegram']] as $kind => $names) {
            foreach ($names as $name) {
                if (! isset($version->manifest['categories'][$kind][$name])) {
                    throw new RuntimeException('В сборке отсутствует '.$kind.':'.$name);
                }
            }
        }
        $this->files->verifyVersion($version);
    }

    private function copyProfile(XrayCustomConfig $source, User $user): XrayCustomConfig
    {
        $copy = $source->replicate();
        $base = $source->base_settings ?? [];
        unset($base['geodata']);
        $copy->fill([
            'name' => self::NAME, 'slug' => self::SLUG,
            'description' => 'Закрытый тест собственных геоданных; доступен только назначенному пользователю.',
            'subtitle' => 'Oksana Universal · тест',
            'base_settings' => $base,
            'geodata_id' => null, 'is_active' => false,
            'is_public' => false, 'is_free' => false, 'include_in_legacy' => false,
            'preserve_source_json' => false, 'sort_order' => (int) XrayCustomConfig::query()->max('sort_order') + 1,
        ])->save();
        $copy->userAssignments()->create(['user_id' => $user->id]);
        $copy->configGroups()->sync($source->configGroups()->allRelatedIds());
        $this->copyGroups($source, $copy);

        return $copy;
    }

    private function copyGroups(XrayCustomConfig $source, XrayCustomConfig $copy): void
    {
        $groups = $source->outboundGroups;
        $mapped = [];
        foreach ($groups as $group) {
            $item = $group->replicate(['fallback_group_id']);
            $item->xray_custom_config_id = $copy->id;
            $item->fallback_group_id = null;
            $item->save();
            $mapped[$group->id] = $item;
        }
        foreach ($groups as $group) {
            if (isset($mapped[$group->fallback_group_id])) {
                $mapped[$group->id]->forceFill(['fallback_group_id' => $mapped[$group->fallback_group_id]->id])->save();
            }
        }
    }

    private function createGrant(XrayCustomConfig $profile, User $user, XrayGeodataVersion $version): XrayGeodataTestGrant
    {
        $source = XrayRoutingGeodata::query()->create([
            'name' => 'Oksana Universal · закрытый тест',
            'description' => 'Личный тестовый набор, не выбирается в общих конфигурациях.',
            'is_active' => false,
            'assets' => [],
        ]);
        $grant = XrayGeodataTestGrant::query()->create([
            'version_id' => $version->id, 'profile_id' => $profile->id,
            'resource_id' => $source->id, 'user_id' => $user->id,
            'expires_at' => now()->addDays(7),
        ]);
        $assets = $this->assets($grant, $version);
        $urls = array_column($assets, 'url', 'file');
        $source->fill([
            'assets' => $assets, 'geosite_url' => $urls['geosite.dat'], 'geoip_url' => $urls['geoip.dat'],
            'last_updated' => now()->toIso8601String(),
        ])->save();
        $profile->forceFill(['geodata_id' => $source->id])->save();

        return $grant;
    }

    private function assets(XrayGeodataTestGrant $grant, XrayGeodataVersion $version): array
    {
        $assets = [];
        foreach ($version->manifest['files'] as $file => $metadata) {
            $relative = URL::temporarySignedRoute('xray-geodata.test-download', $grant->expires_at, [
                'grant' => $grant->id, 'file' => $file,
            ], absolute: false);
            $assets[] = [
                'url' => rtrim((string) config('app.url'), '/').$relative,
                'file' => $file, 'sha256' => $metadata['sha256'],
            ];
        }

        return $assets;
    }

    private function setRouting(XrayCustomConfig $profile): void
    {
        $rules = [
            ['type' => 'field', 'domain' => ['geosite:private'], 'outboundTag' => 'direct'],
            ['type' => 'field', 'ip' => ['geoip:private'], 'outboundTag' => 'direct'],
            ['type' => 'field', 'domain' => ['geosite:oksana-all', 'geosite:oksana-ipcheck'], 'balancerTag' => 'social-vpn'],
            ['type' => 'field', 'ip' => ['geoip:oksana-telegram'], 'balancerTag' => 'social-vpn'],
            ['type' => 'field', 'network' => 'tcp,udp', 'outboundTag' => 'direct'],
        ];
        $route = XrayRouting::query()->create([
            'name' => 'Тест. Соцсети · Oksana Universal',
            'source' => 'custom_site', 'source_key' => self::SLUG,
            'is_active' => true, 'is_global' => false, 'outbound' => null, 'rules' => $rules,
        ]);
        $profile->siteRoutings()->attach($route->id, ['sort_order' => 0, 'mode' => XrayCustomConfig::ROUTING_GROUPED]);
    }

    private function verifyOutput(XrayCustomConfig $profile, User $user, XrayGeodataTestGrant $grant): void
    {
        $output = $this->profiles->build($user, $profile, 'other');
        $records = json_decode($output->content, true, flags: JSON_THROW_ON_ERROR);
        $expected = array_column($grant->resource->assets, 'url', 'file');
        if (count($records) !== 1 || ($records[0]['remarks'] ?? null) !== self::NAME
            || array_column($records[0]['geodata']['assets'] ?? [], 'url', 'file') !== $expected) {
            throw new RuntimeException('Тестовый профиль не сформирован с собственными геоданными.');
        }
        if (! array_any($records[0]['routing']['rules'] ?? [], fn (array $rule): bool => in_array('geosite:oksana-all', $rule['domain'] ?? [], true)
            && ($rule['balancerTag'] ?? null) === 'social-vpn')) {
            throw new RuntimeException('Тестовый профиль не содержит нужного правила.');
        }
    }
}
