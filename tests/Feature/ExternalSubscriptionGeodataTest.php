<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ExternalSubscriptionGeodataSource;
use App\Models\User;
use App\Models\VlessExternalSubscription;
use App\Models\XrayJsonSetting;
use App\Models\XrayRouting;
use App\Models\XrayRoutingGeodata;
use App\Services\ExternalSubscriptions\VlessExternalSubscriptionAccessService;
use App\Services\ExternalSubscriptions\VlessExternalSubscriptionSyncService;
use App\Services\Subscriptions\Builders\ConnectJsonBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ExternalSubscriptionGeodataTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_json_profile_keeps_its_geodata_and_can_use_admin_assets(): void
    {
        $upstreamGeodata = [
            'outbound' => 'upstream',
            'assets' => [
                ['url' => 'https://upstream.example/geosite.dat', 'file' => 'geosite.dat'],
                ['url' => 'https://upstream.example/geoip.dat', 'file' => 'geoip.dat'],
            ],
        ];
        $profiles = [
            $this->profile('First', 'first.example', $upstreamGeodata),
            $this->profile('Second', 'second.example'),
        ];
        Http::fake(['https://subscription.example/json?hwid=*' => Http::response(base64_encode(json_encode($profiles, JSON_THROW_ON_ERROR)))]);
        $selected = XrayRoutingGeodata::query()->create([
            'name' => 'Admin',
            'assets' => [['url' => 'https://admin.example/geosite.dat', 'file' => 'geosite.dat']],
            'is_active' => true,
        ]);
        XrayJsonSetting::query()->create([
            'name' => 'Global',
            'source' => 'manual_global',
            'geodata' => ['assets' => [['url' => 'https://global.example/geoip.dat', 'file' => 'geoip.dat']]],
            'is_active' => true,
        ]);
        $subscription = VlessExternalSubscription::query()->create([
            'name' => 'External',
            'type' => VlessExternalSubscription::TYPE_SUBSCRIPTION,
            'source_format' => 'direct',
            'source_url' => 'https://subscription.example/json',
            'geodata_id' => $selected->id,
            'is_active' => true,
            'is_ready' => true,
        ]);
        $sync = app(VlessExternalSubscriptionSyncService::class);
        $preview = $sync->preview([
            'type' => VlessExternalSubscription::TYPE_SUBSCRIPTION,
            'source_format' => 'direct',
            'source_url' => 'https://subscription.example/json',
        ]);
        $this->assertSame($upstreamGeodata, $preview['full'][0]['json']['geodata']);
        $this->assertArrayNotHasKey('geodata', $preview['full'][1]['json']);

        $synced = $sync->sync($subscription);
        $this->assertEquals($upstreamGeodata, $synced->configs[0]->json['geodata']);
        $this->assertArrayNotHasKey('geodata', $synced->configs[1]->json);

        $this->withoutVite();
        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->get(route('vless-external-subscriptions.edit', $subscription))
            ->assertInertia(fn (Assert $page) => $page
                ->where('subscription.geodata_source', 'source')
                ->where('subscription.configs.0.json.geodata.assets.0.url', 'https://upstream.example/geosite.dat'));

        $sourceProfiles = $this->generatedProfiles($subscription);
        $this->assertSame('https://upstream.example/geosite.dat', $sourceProfiles[0]['geodata']['assets'][0]['url']);
        $this->assertSame('https://upstream.example/geoip.dat', $sourceProfiles[0]['geodata']['assets'][1]['url']);
        $this->assertSame('https://admin.example/geosite.dat', $sourceProfiles[1]['geodata']['assets'][0]['url']);
        $this->assertSame('https://global.example/geoip.dat', $sourceProfiles[1]['geodata']['assets'][1]['url']);

        $subscription->update(['geodata_source' => ExternalSubscriptionGeodataSource::Admin->value]);
        $adminProfiles = $this->generatedProfiles($subscription);
        $this->assertSame('https://admin.example/geosite.dat', $adminProfiles[0]['geodata']['assets'][0]['url']);
        $this->assertSame('https://global.example/geoip.dat', $adminProfiles[0]['geodata']['assets'][1]['url']);
        $this->assertNotSame('upstream', $adminProfiles[0]['geodata']['outbound']);
        $this->assertEquals($upstreamGeodata, $subscription->fresh()->configs[0]->json['geodata']);
    }

    public function test_admin_source_requires_a_selected_resource(): void
    {
        $subscription = VlessExternalSubscription::query()->create([
            'name' => 'External',
            'type' => VlessExternalSubscription::TYPE_SUBSCRIPTION,
            'source_format' => 'direct',
            'source_url' => 'https://subscription.example/json',
        ]);

        $payload = [
            'name' => 'External',
            'type' => VlessExternalSubscription::TYPE_SUBSCRIPTION,
            'source_format' => 'direct',
            'source_url' => 'https://subscription.example/json',
            'geodata_source' => 'admin',
            'geodata_id' => null,
            'include_in_main_subscription' => false,
            'include_in_whitelist' => true,
            'include_in_connect_v2' => true,
            'is_free' => false,
            'is_active' => true,
            'is_ready' => true,
        ];
        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->patchJson(route('vless-external-subscriptions.update', $subscription), $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('geodata_id');

        $resource = XrayRoutingGeodata::query()->create([
            'name' => 'Admin',
            'assets' => [['url' => 'https://admin.example/geosite.dat', 'file' => 'geosite.dat']],
            'is_active' => true,
        ]);
        Http::fake(['https://subscription.example/json?hwid=*' => Http::response('')]);
        $this->patch(route('vless-external-subscriptions.update', $subscription), [
            ...$payload,
            'geodata_id' => $resource->id,
        ])->assertRedirect();
        $this->assertSame(ExternalSubscriptionGeodataSource::Admin, $subscription->fresh()->geodata_source);
        $this->assertSame($resource->id, $subscription->fresh()->geodata_id);
    }

    /** @return array<string, mixed> */
    private function profile(string $name, string $address, ?array $geodata = null): array
    {
        $profile = [
            'remarks' => $name,
            'routing' => ['rules' => [['type' => 'field', 'domain' => ['geosite:provider'], 'outboundTag' => 'proxy']]],
            'outbounds' => [[
                'tag' => 'proxy',
                'protocol' => 'vless',
                'settings' => ['vnext' => [[
                    'address' => $address,
                    'port' => 443,
                    'users' => [['id' => '11111111-1111-1111-1111-111111111111', 'encryption' => 'none']],
                ]]],
            ]],
        ];

        if ($geodata !== null) {
            $profile['geodata'] = $geodata;
        }

        return $profile;
    }

    /** @return array<int, array<string, mixed>> */
    private function generatedProfiles(VlessExternalSubscription $subscription): array
    {
        $nodes = app(VlessExternalSubscriptionAccessService::class)
            ->getNamedNodesForSubscriptionIds(null, [$subscription->id], true);

        return json_decode(
            app(ConnectJsonBuilder::class)->buildForSubscriptionType($nodes, XrayRouting::SUBSCRIPTION_CONNECT_V2)->content,
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
    }
}
