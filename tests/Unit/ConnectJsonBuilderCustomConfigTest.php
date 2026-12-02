<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\DTOs\Subscription\NormalizedNode;
use App\Models\XrayCustomConfig;
use App\Models\XrayCustomConfigOutboundGroup;
use App\Models\XrayCustomConfigGeodata;
use App\Models\XrayJsonSetting;
use App\Models\XrayRouting;
use App\Models\XrayRoutingDnsSettings;
use App\Models\XrayRoutingGeodata;
use App\Services\Subscriptions\Builders\ConnectJsonBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConnectJsonBuilderCustomConfigTest extends TestCase
{
    use RefreshDatabase;

    public function test_stored_external_json_profile_receives_default_geodata_assets(): void
    {
        XrayJsonSetting::query()->create([
            'name' => 'Global JSON',
            'source' => 'manual_global',
            'geodata' => [
                'assets' => [
                    ['url' => 'https://assets.example/geoip.dat', 'file' => 'geoip.dat'],
                    ['url' => 'https://assets.example/geosite.dat', 'file' => 'geosite.dat'],
                ],
            ],
            'is_active' => true,
        ]);

        $node = new NormalizedNode(
            id: 'external-json',
            serverName: 'External JSON',
            sortGroupOrder: 0,
            sortItemOrder: 0,
            protocol: 'vless',
            transport: 'tcp',
            uri: 'vless://11111111-1111-1111-1111-111111111111@external.example.com:443?type=tcp&security=tls&sni=external.example.com#External',
            serverId: 1,
            configId: 1,
            sourceType: 'external_subscription',
            sortServerName: 'external json',
            meta: [
                'name' => 'External JSON',
                'json_profile' => [
                    'outbounds' => [['protocol' => 'freedom', 'tag' => 'proxy']],
                    'routing' => ['domainStrategy' => 'AsIs', 'rules' => [['type' => 'field', 'ip' => ['geoip:ru']]]],
                    'geodata' => [
                        'assets' => [['url' => 'https://upstream.example/geosite.dat', 'file' => 'geosite.dat']],
                    ],
                ],
            ],
        );

        $profiles = json_decode(
            app(ConnectJsonBuilder::class)->buildForSubscriptionType([$node], XrayRouting::SUBSCRIPTION_CONNECT_V2)->content,
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $this->assertSame('https://upstream.example/geosite.dat', data_get($profiles, '0.geodata.assets.0.url'));
        $this->assertSame('geosite.dat', data_get($profiles, '0.geodata.assets.0.file'));
        $this->assertSame('https://assets.example/geoip.dat', data_get($profiles, '0.geodata.assets.1.url'));
        $this->assertSame('geoip.dat', data_get($profiles, '0.geodata.assets.1.file'));
        $this->assertSame('geoip:private', data_get($profiles, '0.routing.rules.0.ip.0'));
    }

    public function test_explicit_site_routes_use_existing_proxy_tag_in_a_stored_external_profile(): void
    {
        $routing = XrayRouting::query()->create([
            'name' => 'Shared sites',
            'is_active' => true,
            'rules' => [
                ['domain' => ['domain:ozon.ru'], 'outboundTag' => 'direct'],
                ['domain' => ['geosite:ads'], 'outboundTag' => 'block'],
                ['network' => 'tcp,udp', 'outboundTag' => 'proxy'],
            ],
        ]);
        $config = XrayCustomConfig::query()->create([
            'name' => 'External sites',
            'slug' => 'external-sites',
            'external_subscription_ids' => [20],
        ]);
        $config->siteRoutings()->attach($routing, ['sort_order' => 0]);
        $node = new NormalizedNode(
            id: 'external-json',
            serverName: 'External JSON',
            sortGroupOrder: 0,
            sortItemOrder: 0,
            protocol: 'vless',
            transport: 'tcp',
            uri: 'vless://11111111-1111-1111-1111-111111111111@external.example.com:443?type=tcp#External',
            serverId: 1,
            configId: 1,
            sourceType: 'external_subscription',
            sortServerName: 'external json',
            meta: [
                'external_subscription_id' => 20,
                'json_profile' => ['outbounds' => [['protocol' => 'vless', 'tag' => 'upstream-vless']]],
            ],
        );

        $profile = json_decode(app(ConnectJsonBuilder::class)->buildForCustomConfig([$node], $config)->content, true, 512, JSON_THROW_ON_ERROR)[0];

        $this->assertSame(['upstream-vless', 'direct', 'block'], array_column($profile['outbounds'], 'tag'));
        $this->assertSame(['direct', 'block', 'upstream-vless'], array_column($profile['routing']['rules'], 'outboundTag'));
    }

    public function test_grouped_custom_config_builds_balancers_routes_fallback_and_direct_default(): void
    {
        $fallback = new XrayCustomConfigOutboundGroup([
            'name' => 'Finland',
            'tag' => 'finland',
            'strategy' => 'leastPing',
            'strategy_settings' => [],
            'is_active' => true,
        ]);
        $primary = new XrayCustomConfigOutboundGroup([
            'name' => 'Germany',
            'tag' => 'germany',
            'strategy' => 'roundRobin',
            'fallback_group_id' => 2,
            'xray_inbound_ids' => [10],
            'external_subscription_ids' => [20],
            'strategy_settings' => [],
            'is_active' => true,
        ]);
        $primary->setRelation('fallbackGroup', $fallback);

        $routing = XrayRouting::query()->create([
            'name' => 'Whitelist',
            'outbound' => 'direct',
            'subscription_types' => ['connect'],
            'xray_inbound_ids' => [10],
            'rules' => ['domain' => ['domain:example.ru']],
            'is_active' => true,
        ]);
        $config = XrayCustomConfig::query()->create(['name' => 'Auto', 'slug' => 'auto', 'base_settings' => []]);
        DB::table('xray_custom_configs')->where('id', $config->id)
            ->update(['xray_routing_ids' => json_encode([$routing->id, 99999], JSON_THROW_ON_ERROR)]);
        DB::table('xray_custom_config_routes')->insert([
            [
                'xray_custom_config_id' => $config->id,
                'name' => 'Catch-all',
                'rules' => '{"network":["tcp","udp"]}',
                'target_type' => 'balancer',
                'target_tag' => 'germany',
                'sort_order' => 2,
                'is_active' => true,
            ],
            [
                'xray_custom_config_id' => $config->id,
                'name' => 'ChatGPT',
                'rules' => '{"domain":["domain:chatgpt.com"]}',
                'target_type' => 'balancer',
                'target_tag' => 'germany',
                'sort_order' => 1,
                'is_active' => true,
            ],
        ]);
        (require database_path('migrations/2026_12_02_120100_backfill_shared_xray_routes.php'))->up();
        $this->assertSame(['Whitelist', 'ChatGPT', 'Catch-all'], $config->siteRoutings->pluck('name')->all());

        $config->setRelation('dnsSettings', new XrayRoutingDnsSettings([
            'servers' => ['8.8.8.8', '1.1.1.1'],
            'query_strategy' => 'UseIPv4',
            'enable_parallel_query' => true,
        ]));
        $config->setRelation('geodata', new XrayRoutingGeodata([
            'assets' => [
                ['file' => 'geosite.dat', 'url' => 'https://example.test/geosite.dat'],
            ],
        ]));
        $happGeodata = XrayRoutingGeodata::query()->create([
            'name' => 'Happ geodata',
            'assets' => [
                ['file' => 'geosite.dat', 'url' => 'https://happ.example.test/geosite.dat'],
            ],
            'is_active' => true,
        ]);
        $config->setRelation('clientGeodata', new Collection([
            new XrayCustomConfigGeodata(['client_key' => 'happ', 'geodata_id' => $happGeodata->id]),
        ]));
        $config->setRelation('outboundGroups', new Collection([$primary, $fallback]));
        $node = new NormalizedNode(
            id: 'node-1',
            serverName: 'Germany 1',
            sortGroupOrder: 0,
            sortItemOrder: 0,
            protocol: 'vless',
            transport: 'tcp',
            uri: 'vless://11111111-1111-1111-1111-111111111111@germany.example.com:443?type=tcp&security=tls&sni=germany.example.com#Germany',
            serverId: 1,
            configId: 1,
            sourceType: 'server',
            sortServerName: 'Germany',
            meta: ['xray_inbound_id' => 10],
        );
        $externalNode = new NormalizedNode(
            id: 'external-1',
            serverName: 'External subscription',
            sortGroupOrder: 0,
            sortItemOrder: 1,
            protocol: 'vless',
            transport: 'tcp',
            uri: 'vless://22222222-2222-2222-2222-222222222222@external.example.com:443?type=tcp&security=tls&sni=external.example.com#External',
            serverId: 2,
            configId: 2,
            sourceType: 'external_subscription',
            sortServerName: 'external subscription',
            meta: ['external_subscription_id' => 20, 'external_subscription_config_id' => 200],
        );

        $payload = json_decode(app(ConnectJsonBuilder::class)->buildForCustomConfig([$node, $externalNode], $config, 'happ')->content, true, 512, JSON_THROW_ON_ERROR);
        $profile = $payload[0];

        $this->assertContains('germany-2', array_column($profile['outbounds'], 'tag'));
        $this->assertSame(['8.8.8.8', '1.1.1.1'], data_get($profile, 'dns.servers'));
        $this->assertSame('direct', data_get($profile, 'geodata.outbound'));
        $this->assertSame('https://happ.example.test/geosite.dat', data_get($profile, 'geodata.assets.0.url'));
        $this->assertSame(['germany-', 'finland-'], data_get($profile, 'observatory.subjectSelector'));
        $this->assertSame('roundRobin', data_get($profile, 'routing.balancers.0.strategy.type'));
        $this->assertStringContainsString('"settings": {}', (string) app(ConnectJsonBuilder::class)->buildForCustomConfig([$node], $config)->content);
        $this->assertSame('leastPing', data_get($profile, 'routing.balancers.1.strategy.type'));
        $this->assertSame('germany-fallback-loop', data_get($profile, 'routing.balancers.0.fallbackTag'));
        $this->assertSame('domain:example.ru', data_get($profile, 'routing.rules.1.domain.0'));
        $this->assertSame('direct', data_get($profile, 'routing.rules.1.outboundTag'));
        $this->assertSame('domain:chatgpt.com', data_get($profile, 'routing.rules.2.domain.0'));
        $this->assertSame('germany', data_get($profile, 'routing.rules.2.balancerTag'));
        $this->assertSame('tcp,udp', data_get($profile, 'routing.rules.3.network'));
        $this->assertSame('germany', data_get($profile, 'routing.rules.3.balancerTag'));
        $this->assertCount(4, $profile['routing']['rules']);
        $this->assertContains('loopback', array_column($profile['outbounds'], 'protocol'));
    }
}
