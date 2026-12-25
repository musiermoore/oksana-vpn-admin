<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTOs\Subscription\SubscriptionBuildResult;
use App\Models\SubscriptionType;
use App\Models\User;
use App\Models\VlessExternalSubscription;
use App\Models\XrayRoutingGeodata;
use App\Services\Geodata\IncyGeodataCompatibility;
use App\Services\Geodata\IncyGeodataHeader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class IncyGeodataHeaderTest extends TestCase
{
    use RefreshDatabase;

    public function test_header_is_automatic_for_all_incy_users_but_not_other_clients(): void
    {
        $first = $this->assets('first');
        $second = $this->assets('second');
        $profile = $this->profile($first);
        $service = app(IncyGeodataCompatibility::class);
        $request = Request::create('/subscription/app', 'GET', server: ['HTTP_USER_AGENT' => 'INCY/2.4.5/macos']);
        $result = $this->buildResult([$profile]);
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $aliceOut = $service->adapt($result, $request, $alice);
        $bobOut = $service->adapt($result, $request, $bob);
        $this->assertSame($result->content, $aliceOut->content);
        $this->assertSame($result->content, $bobOut->content);
        $a = $this->decode($aliceOut->incyRouting);
        $b = $this->decode($bobOut->incyRouting);
        $this->assertSame($first[0]['url'], $a['Geoipurl']);
        $this->assertSame($first[1]['url'], $b['Geositeurl']);
        $this->assertSame($a, $this->decode($service->adapt($result, $request, $alice)->incyRouting));
        $changed = $this->decode($service->adapt($this->buildResult([$this->profile($second)]), $request, $alice)->incyRouting);
        $this->assertGreaterThan((int) $a['LastUpdated'], (int) $changed['LastUpdated']);
        $this->assertSame($a['Name'], $changed['Name']);
        $this->assertSame($second[0]['url'], $changed['Geoipurl']);
        $this->assertSame($b, $this->decode($service->adapt($result, $request, $bob)->incyRouting));
        $this->assertNull($service->adapt($result, Request::create('/subscription/app?app=happ'), $alice)->incyRouting);
        $this->assertNull($service->adapt($result, Request::create('/subscription/app', 'GET', server: ['HTTP_USER_AGENT' => 'OksanaVPN-Client/0.3.0']), $alice)->incyRouting);
        $this->assertNull($service->adapt($this->buildResult([$profile, $this->profile($second)]), $request, $alice)->incyRouting);
        $this->assertNull($service->adapt($this->buildResult([$this->profile($this->assets('unknown', false))]), $request, $alice)->incyRouting);
        $this->assertNull($service->adapt($this->buildResult([$profile, ['routing' => ['rules' => [['ip' => ['geoip:ru']]]]]]), $request, $alice)->incyRouting);

        $response = response('[]')->header('routing', 'happ-routing')->header('autorouting', 'conflicting');
        IncyGeodataHeader::apply($response, $aliceOut->incyRouting);
        $this->assertSame($aliceOut->incyRouting, $response->headers->get('routing'));
        $this->assertFalse($response->headers->has('autorouting'));
        $this->assertSame('24', $response->headers->get('routing-geo-update-interval'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_admin_selects_geo_pair_for_every_incy_subscription_recipient(): void
    {
        $assets = $this->assets('selected');
        $source = XrayRoutingGeodata::query()->where('name', 'selected')->firstOrFail();
        $this->assets('inactive');
        $inactive = XrayRoutingGeodata::query()->where('name', 'inactive')->firstOrFail();
        $inactive->update(['is_active' => false]);
        $uri = 'vless://'.fake()->uuid().'@external.example.com:443?type=tcp#External';
        $external = VlessExternalSubscription::query()->create([
            'name' => 'Free source', 'type' => VlessExternalSubscription::TYPE_DIRECT,
            'source_url' => $uri, 'is_free' => true, 'is_active' => true, 'is_ready' => true,
        ]);
        $external->configs()->create([
            'config_key' => fake()->uuid(), 'name' => 'Free source', 'normalized_name' => 'free source',
            'protocol' => 'vless', 'url' => $uri, 'sort_order' => 0,
        ]);
        $type = SubscriptionType::query()->create([
            'name' => 'Free header', 'slug' => 'free-header-test', 'kind' => 'connect_free', 'format' => 'json',
            'is_active' => true, 'requires_user_token' => false, 'show_expired_placeholder' => false,
        ]);
        $payload = ['name' => $type->name, 'slug' => $type->slug, 'kind' => $type->kind, 'format' => $type->format,
            'is_active' => true, 'requires_user_token' => false, 'show_expired_placeholder' => false,
            'items' => [['source_type' => 'external_subscription', 'source_id' => $external->id, 'sort_order' => 0, 'is_free' => true]],
            'incy_geodata_id' => $source->id];
        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->put(route('subscription-types.update', $type), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($source->id, $type->fresh()->incy_geodata_id);
        $this->get(route('subscription-types.edit', $type))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('SubscriptionTypes/Edit')->where('type.incy_geodata_id', $source->id)
            ->has('incy_geodata_options', 1)->where('incy_geodata_options.0.value', $source->id));
        $url = route('subscription-types.show', ['subscriptionType' => $type->slug]);
        $response = $this->get($url, ['User-Agent' => 'INCY/2.4.5/macos'])->assertOk()->assertHeader('routing-geo-update-interval', '24');
        $this->assertSame($assets[0]['url'], $this->decode($response->headers->get('routing'))['Geoipurl']);
        $this->get($url, ['User-Agent' => 'OksanaVPN-Client/0.3.0'])->assertOk()->assertHeaderMissing('routing');
        $this->get($url, ['User-Agent' => 'Happ'])->assertOk()->assertHeaderMissing('routing');
        $this->put(route('subscription-types.update', $type), [...$payload, 'incy_geodata_id' => $inactive->id])->assertSessionHasErrors('incy_geodata_id');
        unset($payload['incy_geodata_id']);
        $this->put(route('subscription-types.update', $type), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($source->id, $type->fresh()->incy_geodata_id);
        $this->put(route('subscription-types.update', $type), [...$payload, 'incy_geodata_id' => null])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($type->fresh()->incy_geodata_id);
    }

    public function test_explicit_header_is_used_for_mixed_legacy_json_and_uri(): void
    {
        $assets = $this->assets('preferred');
        $legacy = $this->assets('legacy');
        $selection = XrayRoutingGeodata::query()->where('name', 'preferred')->firstOrFail();
        $profiles = [$this->profile($assets), $this->profile($legacy)];
        $service = app(IncyGeodataCompatibility::class);
        $request = Request::create('/subscription/app?app=incy');
        $result = $service->adapt($this->buildResult($profiles), $request, null, $selection);
        $this->assertSame($assets[1]['url'], $this->decode($result->incyRouting)['Geositeurl']);
        $body = json_decode($result->content, true, flags: JSON_THROW_ON_ERROR);
        foreach ($body as $i => $item) {
            $this->assertSame($profiles[$i]['routing'], $item['routing']);
        }
        $this->assertSame($profiles[0]['geodata'], $body[0]['geodata']);
        $this->assertArrayNotHasKey('geodata', $body[1]);
        $uri = new SubscriptionBuildResult('synthetic-uri', 'text/plain', 'txt');
        $out = $service->adapt($uri, $request, null, $selection);
        $this->assertSame('synthetic-uri', $out->content);
        $this->assertSame($assets[0]['url'], $this->decode($out->incyRouting)['Geoipurl']);
    }

    private function assets(string $name, bool $persist = true): array
    {
        $assets = [
            ['file' => 'geoip.dat', 'url' => 'https://geodata.example.test/'.$name.'/geoip.dat'],
            ['file' => 'geosite.dat', 'url' => 'https://geodata.example.test/'.$name.'/geosite.dat'],
        ];
        if ($persist) {
            XrayRoutingGeodata::query()->create(['name' => $name, 'assets' => $assets,
                'geoip_url' => $assets[0]['url'], 'geosite_url' => $assets[1]['url'], 'is_active' => true]);
        }

        return $assets;
    }

    private function profile(array $assets): array
    {
        return ['geodata' => ['assets' => $assets], 'routing' => ['rules' => [['domain' => ['geosite:private']]]]];
    }

    private function buildResult(array $profiles): SubscriptionBuildResult
    {
        return new SubscriptionBuildResult(json_encode($profiles, JSON_THROW_ON_ERROR), 'application/json', 'json');
    }

    private function decode(?string $header): array
    {
        $this->assertNotNull($header);
        $this->assertStringStartsWith('incy://routing/add/', $header);

        return json_decode(base64_decode(substr($header, strlen('incy://routing/add/')), true), true, flags: JSON_THROW_ON_ERROR);
    }
}
