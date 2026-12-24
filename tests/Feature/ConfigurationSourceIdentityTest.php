<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Proxy;
use App\Models\Server;
use App\Models\SubscriptionType;
use App\Models\User;
use App\Models\VlessConfig;
use App\Models\VlessExternalSubscription;
use App\Models\XrayCustomConfig;
use App\Models\XrayInbound;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class ConfigurationSourceIdentityTest extends TestCase
{
    use RefreshDatabase;

    public function test_inbound_selection_does_not_add_related_proxies_to_json_or_uri_preview_and_delivery(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'is_active' => true, 'uuid' => fake()->uuid()]);
        [$inbounds, $proxies] = $this->sources($admin);
        $payload = $this->payload($inbounds);
        $this->actingAs($admin)->postJson(route('xray-custom-configs.preview-draft'), $payload)
            ->assertOk()->assertJsonCount(2, 'profiles')->assertJsonCount(2, 'content')
            ->assertDontSee('proxy-one.example.test')->assertDontSee('proxy-two.example.test');
        $this->postJson(route('xray-custom-configs.preview-draft'), [...$payload, 'proxy_ids' => $proxies])
            ->assertOk()->assertJsonCount(4, 'profiles')->assertJsonCount(4, 'content')
            ->assertSee('proxy-one.example.test')->assertSee('proxy-two.example.test');
        $this->postJson(route('xray-custom-configs.preview-draft'), [...$payload, 'output_format' => 'uri'])
            ->assertOk()->assertJsonCount(2, 'profiles')->assertDontSee('proxy-one.example.test')->assertDontSee('proxy-two.example.test');
        $this->postJson(route('xray-custom-configs.preview-draft'), [...$payload, 'output_format' => 'uri', 'proxy_ids' => $proxies])
            ->assertOk()->assertJsonCount(4, 'profiles')->assertSee('proxy-one.example.test')->assertSee('proxy-two.example.test');

        $this->post(route('xray-custom-configs.store'), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $config = XrayCustomConfig::query()->where('slug', $payload['slug'])->sole();
        $url = $this->subscriptionUrl($config, $admin, 'json');
        $this->get($url)->assertOk()->assertJsonCount(2)->assertDontSee('proxy-one.example.test')->assertDontSee('proxy-two.example.test');

        $config->update(['proxy_ids' => [$proxies[0]]]);
        $this->get($url)->assertOk()->assertJsonCount(3)->assertSee('proxy-one.example.test')->assertDontSee('proxy-two.example.test');

        $uri = XrayCustomConfig::query()->create([
            'name' => 'URI fixture', 'slug' => 'uri-identity', 'configuration_type' => 'custom', 'output_format' => 'uri',
            'is_active' => true, 'is_public' => true, 'is_free' => true, 'xray_inbound_ids' => $inbounds,
        ]);
        $uriUrl = $this->subscriptionUrl($uri, $admin, 'uri');
        $content = base64_decode($this->get($uriUrl)->assertOk()->getContent(), true);
        $this->assertCount(2, explode("
", $content));
        $this->assertStringNotContainsString('proxy-one.example.test', $content);
        $uri->update(['proxy_ids' => $proxies]);
        $content = base64_decode($this->get($uriUrl)->assertOk()->getContent(), true);
        $this->assertCount(4, explode("
", $content));
        $this->assertStringContainsString('proxy-one.example.test', $content);
        $this->assertStringContainsString('proxy-two.example.test', $content);
    }

    public function test_grouped_inbound_and_proxy_sources_remain_separate(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'is_active' => true, 'uuid' => fake()->uuid()]);
        [$inbounds, $proxies] = $this->sources($admin);
        $payload = [...$this->payload($inbounds), 'proxy_ids' => $proxies, 'outbound_groups_json' => json_encode([
            ['name' => 'Direct', 'tag' => 'direct-nodes', 'strategy' => 'roundRobin', 'is_active' => true, 'xray_inbound_ids' => $inbounds],
            ['name' => 'Proxy', 'tag' => 'proxy-nodes', 'strategy' => 'roundRobin', 'is_active' => true, 'proxy_ids' => $proxies],
        ], JSON_THROW_ON_ERROR)];
        $response = $this->actingAs($admin)->postJson(route('xray-custom-configs.preview-draft'), $payload)
            ->assertOk()->assertJsonCount(1, 'content')->assertJsonCount(6, 'content.0.outbounds');
        $this->assertGroupAddresses($response->json('content.0.outbounds'));
        $this->post(route('xray-custom-configs.store'), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $config = XrayCustomConfig::query()->where('slug', $payload['slug'])->sole();
        $response = $this->get($this->subscriptionUrl($config, $admin, 'json'))
            ->assertOk()->assertJsonCount(1)->assertJsonCount(6, '0.outbounds');
        $this->assertGroupAddresses($response->json('0.outbounds'));
    }

    public function test_explicit_profile_can_change_source_composition_without_replacing_subscription_item(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'is_active' => true, 'uuid' => fake()->uuid()]);
        [$inbounds, $proxies] = $this->sources($admin);
        $payload = [...$this->payload([$inbounds[0]]), 'configuration_type' => 'inbound'];
        $this->actingAs($admin)->post(route('xray-custom-configs.store'), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $profile = XrayCustomConfig::query()->where('slug', $payload['slug'])->sole();
        $this->assertFalse($profile->include_in_legacy);
        $url = $this->subscriptionUrl($profile, $admin, 'json');
        $this->get($url)->assertOk()->assertJsonCount(1);
        $mixed = [...$payload, 'configuration_type' => 'custom', 'xray_inbound_ids' => $inbounds, 'proxy_ids' => [$proxies[0]]];
        $this->postJson(route('xray-custom-configs.preview-edit-draft', $profile), $mixed)->assertOk()->assertJsonCount(3, 'profiles');
        $this->put(route('xray-custom-configs.update', $profile), $mixed)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('custom', $profile->fresh()->configuration_type);
        $this->assertFalse($profile->fresh()->include_in_legacy);
        $this->get($url)->assertOk()->assertJsonCount(3);
    }

    public function test_legacy_profile_does_not_change_internal_type(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'is_active' => true]);
        [$inbounds] = $this->sources($admin);
        $legacy = XrayCustomConfig::query()->create([
            'name' => 'Legacy fixture', 'slug' => 'legacy-fixture', 'configuration_type' => 'custom',
            'include_in_legacy' => true, 'xray_inbound_ids' => [$inbounds[0]], 'is_active' => true,
        ]);
        $payload = [...$this->payload([$inbounds[0]]), 'slug' => $legacy->slug, 'configuration_type' => 'inbound'];
        $this->actingAs($admin)->putJson(route('xray-custom-configs.update', $legacy), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('configuration_type');
        $this->assertSame('custom', $legacy->fresh()->configuration_type);
    }

    public function test_edit_keeps_selected_legacy_external_node_without_expanding_feed(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'is_active' => true]);
        $feed = VlessExternalSubscription::query()->create([
            'name' => 'Legacy feed', 'type' => 'direct', 'source_url' => 'vless://'.fake()->uuid().'@example.test:443',
            'is_active' => true, 'is_ready' => true,
        ]);
        $node = $feed->configs()->create(['config_key' => fake()->uuid(), 'name' => 'Legacy selected node', 'normalized_name' => 'Legacy selected node', 'protocol' => 'vless',
            'url' => 'vless://'.fake()->uuid().'@selected.example.test:443', 'sort_order' => 0]);
        $profile = XrayCustomConfig::query()->create([
            'name' => 'Legacy selected profile', 'slug' => 'legacy-selected-profile', 'configuration_type' => 'custom',
            'external_subscription_config_ids' => [$node->id], 'external_subscription_ids' => null, 'is_active' => true,
        ]);
        $this->actingAs($admin)->get(route('xray-custom-configs.edit', $profile))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('config.external_subscription_config_ids', [$node->id])
                ->where('config.external_subscription_ids', []));
    }

    private function assertGroupAddresses(array $outbounds): void
    {
        $addresses = collect($outbounds)->pluck('settings.vnext.0.address', 'tag');
        $this->assertSame('192.0.2.1', $addresses['direct-nodes-1']);
        $this->assertSame('192.0.2.1', $addresses['direct-nodes-2']);
        $this->assertEqualsCanonicalizing(['proxy-one.example.test', 'proxy-two.example.test'], [
            $addresses['proxy-nodes-1'], $addresses['proxy-nodes-2'],
        ]);
    }

    private function sources(User $user): array
    {
        $server = Server::query()->create([
            'name' => 'Local fixture', 'code' => 'FIX', 'ip' => '192.0.2.1', 'is_active' => true,
            'type' => Server::TYPE_VLESS,
        ]);
        $inbounds = [];
        $proxies = [];
        foreach (['one', 'two'] as $index => $suffix) {
            $inbound = XrayInbound::query()->create([
                'server_id' => $server->id, 'external_id' => $index + 81, 'is_active' => true, 'is_public' => true,
            ]);
            $inbounds[] = $inbound->id;
            VlessConfig::query()->create([
                'user_id' => $user->id, 'server_id' => $server->id, 'xray_inbound_id' => $inbound->id,
                'name' => 'fixture-'.$suffix, 'uuid' => fake()->uuid(), 'port' => 443, 'is_active' => true, 'enable' => true,
                'protocol' => 'vless', 'type' => $index === 0 ? 'tcp' : 'xhttp', 'encryption' => 'none', 'security' => 'none',
            ]);
            $host = 'proxy-'.$suffix.'.example.test';
            $proxy = Proxy::query()->create([
                'name' => $host, 'server_id' => $server->id, 'xray_inbound_id' => $inbound->id, 'is_ready' => true,
            ]);
            $proxy->hosts()->create(['host' => $host, 'port' => 8443, 'sort' => 0, 'is_active' => true]);
            $proxies[] = $proxy->id;
        }

        return [$inbounds, $proxies];
    }

    private function payload(array $inbounds): array
    {
        return [
            'configuration_type' => 'custom', 'output_format' => 'json',
            'name' => 'Selected sources fixture', 'slug' => 'selected-sources', 'xray_inbound_ids' => $inbounds, 'proxy_ids' => [],
            'external_subscription_config_ids' => [], 'external_subscription_ids' => [], 'site_routing_ids' => [],
            'base_settings_json' => '{}', 'outbound_groups_json' => '[]', 'subtitle' => 'Fixture subtitle',
            'is_active' => true, 'is_public' => true, 'is_free' => true, 'sort_order' => 0,
        ];
    }

    private function subscriptionUrl(XrayCustomConfig $config, User $user, string $format): string
    {
        $type = SubscriptionType::query()->create([
            'name' => 'Selected fixture '.$format, 'slug' => 'selected-fixture-'.$format,
            'kind' => $format === 'json' ? 'connect_v2' : 'connect', 'format' => $format,
            'is_active' => true, 'requires_user_token' => true, 'show_expired_placeholder' => false,
        ]);
        $type->items()->create(['source_type' => 'xray_custom_config', 'source_id' => $config->id, 'sort_order' => 0, 'is_enabled' => true, 'is_free' => true]);

        return route('subscription-types.show', ['subscriptionType' => $type->slug, 'token' => $user->uuid]);
    }
}
