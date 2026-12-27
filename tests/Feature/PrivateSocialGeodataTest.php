<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTOs\Subscription\SubscriptionBuildResult;
use App\Models\SubscriptionType;
use App\Models\SubscriptionTypeItem;
use App\Models\User;
use App\Models\VlessExternalSubscription;
use App\Models\XrayCustomConfig;
use App\Models\XrayGeodataBuilder;
use App\Models\XrayGeodataTestGrant;
use App\Models\XrayGeodataVersion;
use App\Models\XrayRouting;
use App\Models\XrayRoutingGeodata;
use App\Services\Geodata\GeodataBuildService;
use App\Services\Geodata\IncyGeodataCompatibility;
use App\Services\Geodata\PrivateSocialTestService;
use App\Services\Subscriptions\Builders\ConnectJsonBuilder;
use App\Services\Subscriptions\ConnectJsonProfileOrderer;
use App\Services\Subscriptions\ConnectJsonProfileSettingsProvider;
use App\Services\Subscriptions\XrayCustomConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Mockery;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class PrivateSocialGeodataTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = storage_path('framework/testing/private-geo-'.bin2hex(random_bytes(6)));
        config(['geodata.storage_path' => $this->directory, 'app.url' => 'https://panel.example']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_private_profile_then_signed_dat_only_for_valid_grant_and_correct_user(): void
    {
        $owner = User::factory()->create(['is_admin' => true]);
        $owner->subscriptions()->create([
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(), 'price' => 0, 'source' => 'test',
        ]);
        $other = User::factory()->create();
        $health = User::factory()->create(['is_health_check_user' => true]);
        $source = XrayCustomConfig::query()->create([
            'name' => 'Original', 'slug' => 'original', 'is_active' => true, 'is_public' => true,
            'is_free' => false, 'output_format' => 'json',
        ]);
        $source->outboundGroups()->create(['name' => 'Social', 'tag' => 'social-vpn', 'strategy' => 'leastPing', 'is_active' => true, 'sort_order' => 0]);
        $originalRule = XrayRouting::query()->create(['name' => 'Original rule', 'source' => 'custom_site', 'rules' => [['type' => 'field', 'network' => 'tcp,udp', 'outboundTag' => 'direct']], 'is_active' => true]);
        $source->siteRoutings()->attach($originalRule, ['mode' => 'grouped', 'sort_order' => 0]);
        $type = SubscriptionType::query()->create([
            'name' => 'app-test', 'slug' => 'app-test', 'kind' => 'connect_v2', 'format' => 'json',
            'is_active' => true, 'requires_user_token' => true,
        ]);
        $version = $this->buildDraft();
        $profiles = Mockery::mock(XrayCustomConfigService::class);
        $profiles->shouldReceive('build')->once()->andReturnUsing(function (User $user, XrayCustomConfig $profile): SubscriptionBuildResult {
            return new SubscriptionBuildResult(json_encode([[
                'remarks' => $profile->name,
                'geodata' => app(ConnectJsonProfileSettingsProvider::class)->geodataFromSettings($profile->geodata, $profile->id),
                'routing' => ['rules' => $profile->siteRoutings()->sole()->rules],
            ]], JSON_THROW_ON_ERROR), 'application/json', 'json');
        });
        $this->app->instance(XrayCustomConfigService::class, $profiles);
        $profile = app(PrivateSocialTestService::class)->create($source, $owner, $type, $version);
        $grant = XrayGeodataTestGrant::query()->sole();
        $this->assertFalse($profile->is_public);
        $this->assertFalse($profile->is_free);
        $this->assertFalse($profile->include_in_legacy);
        $this->assertTrue($profile->is_active);
        $this->assertSame([$owner->id], $profile->userAssignments()->pluck('user_id')->all());
        // Saving a subscription composition must not grant the technical account access to this private test.
        $this->assertTrue(app(\App\Repositories\SubscriptionTypeRepository::class)->assignCustomConfigsToSourceUser([$profile->id]));
        $this->assertSame([$owner->id], $profile->userAssignments()->pluck('user_id')->all());
        $this->assertSame([$profile->id], $type->items()->where('source_type', SubscriptionTypeItem::SOURCE_XRAY_CUSTOM_CONFIG)->pluck('source_id')->all());
        $this->assertSame([$originalRule->id], $source->siteRoutings()->pluck('xray_routings.id')->all());
        $this->assertTrue($source->fresh()->is_public);
        $this->assertFalse($grant->resource->is_active);
        $this->assertNull($version->fresh()->published_at);
        $this->assertNull(app(ConnectJsonProfileSettingsProvider::class)->geodataFromSettings($grant->resource, $source->id));
        $this->assertNull(app(ConnectJsonProfileSettingsProvider::class)->geodataFromAssets($grant->resource->assets));

        $signed = $grant->resource->geosite_url;
        $relative = parse_url($signed, PHP_URL_PATH).'?'.parse_url($signed, PHP_URL_QUERY);
        $this->get($relative)->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
        $this->get(parse_url($signed, PHP_URL_PATH))->assertForbidden();
        $this->get(route('xray-geodata.download', [$version->builder_id, $version->version, 'geosite.dat']))->assertNotFound();

        $builder = Mockery::mock(ConnectJsonBuilder::class);
        $builder->shouldReceive('buildForCustomConfig')->once()
            ->andReturn(new SubscriptionBuildResult('[{"remarks":"Тест. Соцсети"}]', 'application/json', 'json'));
        $orderer = app(ConnectJsonProfileOrderer::class);
        foreach ([$owner, $other, $health] as $user) {
            $result = $orderer->build($builder, [], [], $user, customConfigIds: [$profile->id]);
            $this->assertSame($user->id === $owner->id ? [['remarks' => 'Тест. Соцсети']] : [], json_decode($result->content, true));
        }

        $profile->userAssignments()->create(['user_id' => $other->id]);
        $this->get($relative)->assertForbidden();
        $result = $orderer->build($builder, [], [], $owner, customConfigIds: [$profile->id]);
        $this->assertSame([], json_decode($result->content, true));
        $profile->userAssignments()->where('user_id', $other->id)->delete();
        $this->travel(8)->days();
        $this->get($relative)->assertForbidden();
        $result = $orderer->build($builder, [], [], $owner, customConfigIds: [$profile->id]);
        $this->assertSame([], json_decode($result->content, true));
    }

    public function test_incy_subscription_delivers_private_data_header_and_expands_mixed_sets(): void
    {
        $owner = User::factory()->create(['uuid' => fake()->uuid()]);
        $owner->subscriptions()->create([
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(), 'price' => 0, 'source' => 'test',
        ]);
        $other = User::factory()->create(['uuid' => fake()->uuid()]);
        $uri = 'vless://'.fake()->uuid().'@example.test:443?type=tcp&security=none#Test';
        $external = VlessExternalSubscription::query()->create([
            'name' => 'Test external', 'type' => 'direct', 'source_url' => $uri,
            'is_free' => true, 'is_active' => true, 'is_ready' => true,
        ]);
        $external->configs()->create([
            'config_key' => fake()->uuid(), 'name' => 'Test', 'normalized_name' => 'test',
            'protocol' => 'vless', 'url' => $uri, 'sort_order' => 0,
        ]);
        $source = XrayCustomConfig::query()->create([
            'name' => 'Original', 'slug' => 'original', 'is_active' => true, 'is_public' => true,
            'is_free' => false, 'output_format' => 'json',
        ]);
        $source->outboundGroups()->create([
            'name' => 'Social', 'tag' => 'social-vpn', 'strategy' => 'leastPing', 'is_active' => true,
            'sort_order' => 0, 'external_subscription_ids' => [$external->id],
        ]);
        $type = SubscriptionType::query()->create([
            'name' => 'app-test', 'slug' => 'app-test', 'kind' => 'connect_v2', 'format' => 'json',
            'is_active' => true, 'requires_user_token' => true,
        ]);
        $version = $this->buildDraft();
        $profile = app(PrivateSocialTestService::class)->create($source, $owner, $type, $version);
        $url = route('subscription-types.show', ['subscriptionType' => $type->slug, 'token' => $owner->uuid]);
        $plain = $this->getJson($url, ['User-Agent' => 'OksanaVPN-Client/0.3.0'])->assertOk()->json();
        $this->assertNotEmpty($plain[0]['geodata']['assets']);
        $this->assertSame(['geosite:oksana-all', 'geosite:oksana-ipcheck'], $plain[0]['routing']['rules'][2]['domain']);
        $incyHeaders = ['User-Agent' => 'INCY/2.4.5/macos CFNetwork/3896.200.61 Darwin/27.2.0'];
        $response = $this->getJson($url, $incyHeaders)->assertOk()->assertJsonCount(1);
        $header = $response->headers->get('routing');
        $this->assertStringStartsWith('incy://routing/add/', $header);
        $decoded = json_decode(base64_decode(substr($header, strlen('incy://routing/add/')), true), true, flags: JSON_THROW_ON_ERROR);
        $expectedUrls = array_column($plain[0]['geodata']['assets'], 'url', 'file');
        $this->assertSame($expectedUrls['geoip.dat'], $decoded['Geoipurl']);
        $this->assertSame($expectedUrls['geosite.dat'], $decoded['Geositeurl']);
        $this->assertSame('Oksana VPN Geodata', $decoded['Name']);
        $this->assertGreaterThan(0, (int) $decoded['LastUpdated']);
        $response->assertHeader('routing-geo-update-interval', '24');
        $this->assertSame($plain[0]['routing'], $response->json('0.routing'));
        $this->getJson($url, $incyHeaders)->assertHeader('routing', $header);

        // Deliberately different pair: a single INCY header cannot represent both.
        $legacy = ['geodata' => ['assets' => [
            ['file' => 'geoip.dat', 'url' => 'https://other.example.test/geoip.dat'],
            ['file' => 'geosite.dat', 'url' => 'https://other.example.test/geosite.dat'],
        ]]];
        $compatibility = app(IncyGeodataCompatibility::class);
        $request = Request::create('/subscription/app-test?app=incy');
        $mixed = new SubscriptionBuildResult(json_encode([json_decode($this->getJson($url, ['User-Agent' => 'OksanaVPN-Client/0.3.0'])->getContent(), false, flags: JSON_THROW_ON_ERROR)[0], $legacy], JSON_THROW_ON_ERROR), 'application/json', 'json');
        $adapted = $compatibility->adapt($mixed, $request, $owner);
        $this->assertNull($adapted->incyRouting);
        $expandedResponse = response($adapted->content);
        $response = TestResponse::fromBaseResponse($expandedResponse);
        $this->assertArrayNotHasKey('geodata', $response->json('0'));
        $this->assertSame(['domain:local.example'], $response->json('0.routing.rules.0.domain'));
        $this->assertSame(['10.0.0.0/8'], $response->json('0.routing.rules.1.ip'));
        $this->assertSame(['domain:example.org', 'domain:myip.com'], $response->json('0.routing.rules.2.domain'));
        $this->assertSame('social-vpn', $response->json('0.routing.rules.2.balancerTag'));
        $this->assertSame(['192.0.2.0/24'], $response->json('0.routing.rules.3.ip'));
        $this->assertSame($plain[0]['outbounds'], $response->json('0.outbounds'));
        $this->assertSame($plain[0]['routing']['rules'][4], $response->json('0.routing.rules.4'));
        $expanded = json_decode($response->getContent(), false, flags: JSON_THROW_ON_ERROR)[0];
        $this->assertInstanceOf(\stdClass::class, $expanded->routing->balancers[0]->strategy->settings);
        $empty = $this->directory.'/no-dat-files';
        File::ensureDirectoryExists($empty);
        $path = $empty.'/profile.json';
        File::put($path, json_encode($expanded, JSON_THROW_ON_ERROR));
        $xray = new Process([(string) config('geodata.xray_binary'), 'run', '-test', '-config', $path], null, ['XRAY_LOCATION_ASSET' => $empty, 'xray_location_asset' => $empty]);
        $xray->run();
        $this->assertTrue($xray->isSuccessful(), $xray->getErrorOutput().' '.$xray->getOutput());
        $otherUrl = route('subscription-types.show', ['subscriptionType' => $type->slug, 'token' => $other->uuid]);
        $this->getJson($otherUrl, $incyHeaders)->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.remarks', 'Ваша подписка закончилась 🚨')->assertDontSee('Тест. Соцсети')
            ->assertDontSee('geodata-test-assets')->assertHeaderMissing('routing');
        $this->getJson($url.'&app=other', $incyHeaders)->assertOk()->assertHeaderMissing('routing')->assertJsonPath('0.routing.rules.2.domain.0', 'geosite:oksana-all');
        // A selected public subscription-wide set cannot expose a private grant.
        $publicSource = XrayRoutingGeodata::query()->create([
            'name' => 'Public selection', 'is_active' => true,
            'geoip_url' => 'https://public.example.test/ip.dat', 'geosite_url' => 'https://public.example.test/site.dat',
            'assets' => [
                ['file' => 'geoip.dat', 'url' => 'https://public.example.test/ip.dat'],
                ['file' => 'geosite.dat', 'url' => 'https://public.example.test/site.dat'],
            ],
        ]);
        $type->update(['incy_geodata_id' => $publicSource->id]);
        $selected = $this->getJson($url, $incyHeaders)->assertOk()->assertDontSee('geodata-test-assets');
        $selectedHeader = json_decode(base64_decode(substr($selected->headers->get('routing'), strlen('incy://routing/add/')), true), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($publicSource->geoip_url, $selectedHeader['Geoipurl']);
        $this->assertSame($publicSource->geosite_url, $selectedHeader['Geositeurl']);
        $selected->assertJsonPath('0.routing.rules.2.domain.0', 'domain:example.org');
        $otherSelected = $this->getJson($otherUrl, $incyHeaders)->assertOk()->assertDontSee('Тест. Соцсети')->assertDontSee('geodata-test-assets');
        $this->assertStringNotContainsString('geodata-test-assets', base64_decode(substr($otherSelected->headers->get('routing'), strlen('incy://routing/add/')), true));
        $type->update(['incy_geodata_id' => null]);
        $routing = $profile->siteRoutings()->sole();
        $rules = $routing->rules;
        $rules[2]['domain'] = ['geosite:oksana-all@unsupported'];
        $routing->update(['rules' => $rules]);
        // Native DAT lookup can represent attribute filters without expansion;
        // the mixed-set fallback must still reject unsupported attributes.
        $updated = $this->getJson($url, $incyHeaders)->assertOk()
            ->assertJsonPath('0.routing.rules.2.domain.0', 'geosite:oksana-all@unsupported')->json('0');
        $this->getJson($url, ['User-Agent' => 'OksanaVPN-Client/0.3.0'])->assertOk()->assertJsonPath('0.routing.rules.2.domain.0', 'geosite:oksana-all@unsupported');
        $this->expectException(ServiceUnavailableHttpException::class);
        $compatibility->adapt(new SubscriptionBuildResult(json_encode([$updated, $legacy], JSON_THROW_ON_ERROR), 'application/json', 'json'), $request, $owner);
    }

    public function test_incy_public_version_and_domain_types_remain_exact(): void
    {
        $builder = XrayGeodataBuilder::query()->create([
            'name' => 'Types', 'sources' => [],
            'categories' => [
                ['kind' => 'geosite', 'name' => 'types', 'rules' => "domain:example.org\nfull:exact.example\nkeyword:fragment\nregexp:^host[0-9]+\\.example$"],
                ['kind' => 'geoip', 'name' => 'ips', 'rules' => "192.0.2.0/24\n2001:db8::/32"],
            ],
        ]);
        $service = app(GeodataBuildService::class);
        $version = $service->build($builder);
        $service->publish($builder, $version);
        $assets = $builder->fresh()->geodata->assets;
        $profile = [
            'geodata' => ['assets' => $assets],
            'routing' => ['rules' => [['type' => 'field', 'domain' => ['geosite:types'], 'ip' => ['geoip:ips'], 'network' => 'tcp', 'outboundTag' => 'direct']]],
            'dns' => ['servers' => [['address' => '8.8.8.8', 'domains' => ['geosite:types'], 'expectIPs' => ['geoip:ips']]]],
        ];
        $result = new SubscriptionBuildResult(json_encode([$profile], JSON_THROW_ON_ERROR), 'application/json', 'json');
        $request = Request::create('/subscription/free?app=incy');
        $compatibility = app(IncyGeodataCompatibility::class);
        $direct = $compatibility->adapt($result, $request);
        $this->assertSame($result->content, $direct->content);
        $this->assertStringStartsWith('incy://routing/add/', $direct->incyRouting);
        $decoded = json_decode(base64_decode(substr($direct->incyRouting, strlen('incy://routing/add/')), true), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(array_column($assets, 'url', 'file')['geoip.dat'], $decoded['Geoipurl']);
        $this->assertSame(array_column($assets, 'url', 'file')['geosite.dat'], $decoded['Geositeurl']);
        $mixed = new SubscriptionBuildResult(json_encode([$profile, ['geodata' => ['assets' => [
            ['file' => 'geoip.dat', 'url' => 'https://other.example.test/ip.dat'],
            ['file' => 'geosite.dat', 'url' => 'https://other.example.test/site.dat'],
        ]]]], JSON_THROW_ON_ERROR), 'application/json', 'json');
        $output = json_decode($compatibility->adapt($mixed, $request)->content, true, flags: JSON_THROW_ON_ERROR)[0];
        $domains = ['domain:example.org', 'full:exact.example', 'keyword:fragment', 'regexp:^host[0-9]+\\.example$'];
        $ips = ['192.0.2.0/24', '2001:db8::/32'];
        $this->assertEqualsCanonicalizing($domains, $output['routing']['rules'][0]['domain']);
        $this->assertEqualsCanonicalizing($ips, $output['routing']['rules'][0]['ip']);
        $this->assertEqualsCanonicalizing($domains, $output['dns']['servers'][0]['domains']);
        $this->assertEqualsCanonicalizing($ips, $output['dns']['servers'][0]['expectIPs']);
        $this->assertSame('tcp', $output['routing']['rules'][0]['network']);
        $this->assertArrayNotHasKey('geodata', $output);
        $version->update(['published_at' => null]);
        $this->expectException(ServiceUnavailableHttpException::class);
        $compatibility->adapt($result, $request);
    }

    private function buildDraft(): XrayGeodataVersion
    {
        $builder = XrayGeodataBuilder::query()->create([
            'name' => 'Fixture', 'sources' => [],
            'categories' => [
                ['kind' => 'geosite', 'name' => 'private', 'rules' => 'domain:local.example'],
                ['kind' => 'geosite', 'name' => 'oksana-all', 'rules' => 'domain:example.org'],
                ['kind' => 'geosite', 'name' => 'oksana-ipcheck', 'rules' => 'domain:myip.com'],
                ['kind' => 'geoip', 'name' => 'private', 'rules' => '10.0.0.0/8'],
                ['kind' => 'geoip', 'name' => 'oksana-telegram', 'rules' => '192.0.2.0/24'],
            ],
        ]);

        return app(GeodataBuildService::class)->build($builder);
    }
}
