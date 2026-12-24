<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTOs\Subscription\NormalizedNode;
use App\Models\ConfigGroup;
use App\Models\Server;
use App\Models\SubscriptionType;
use App\Models\User;
use App\Models\VlessExternalSubscription;
use App\Models\XrayCustomConfig;
use App\Models\XrayInbound;
use App\Models\XrayRouting;
use App\Services\Subscriptions\Builders\ConnectJsonBuilder;
use App\Services\Subscriptions\ConfigurationSourceSelector;
use App\Services\Subscriptions\UserSubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class UnifiedConfigurationTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_contains_only_profiles_and_inbound_settings_use_existing_local_sources(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $server = Server::query()->create(['name' => 'Fixture server', 'code' => 'TEST', 'ip' => '192.0.2.1', 'type' => Server::TYPE_VLESS]);
        $inbound = XrayInbound::query()->create([
            'server_id' => $server->id, 'external_id' => 42, 'is_active' => true, 'is_public' => true,
            'params' => ['protocol' => 'vless', 'remark' => 'Fixture inbound', 'port' => 443],
        ]);
        $external = $this->source('Feed');
        $profile = XrayCustomConfig::query()->create([
            'name' => 'Ready profile', 'slug' => 'ready-profile', 'configuration_type' => 'external_subscription',
            'external_subscription_ids' => [$external->id], 'output_format' => 'uri', 'is_active' => true,
        ]);
        $this->actingAs($admin)->get(route('xray-custom-configs.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('XrayCustomConfigs/Index')
                ->missing('sources')->has('configs', 1)->where('configs.0.id', $profile->id)
                ->where('app.navigation.1.items.0.label', 'Серверы')
                ->where('app.navigation.1.items.1.href', route('proxies.index'))
                ->where('app.navigation.1.items.2.href', route('vless-external-subscriptions.index'))
                ->where('app.navigation.1.items.3.href', route('xray-custom-configs.index'))
                ->where('app.navigation.1.items.4.href', route('subscription-types.index')));
        $this->get(route('xray-custom-configs.create', ['type' => 'inbound', 'source' => $inbound->id]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('config.configuration_type', 'inbound')
                ->where('config.xray_inbound_ids', [$inbound->id])
                ->where('targets.servers.0.xray_inbounds.0.protocols', ['vless'])
                ->where('targets.external_subscriptions.0.configs.0.protocols', ['vless'])
                ->missing('targets.external_subscriptions.0.configs.0.url')
                ->missing('targets.external_subscriptions.0.configs.0.json'));
        $this->get(route('inbound-settings.edit', $inbound))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('inbound.protocol', 'vless')->where('inbound.external_id', 42));
        $originalParams = $inbound->fresh()->params;
        $this->put(route('inbound-settings.update', $inbound), [
            'is_active' => true, 'is_public' => false, 'is_visible_in_connect' => false, 'is_visible_in_connect_v2' => true,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse($inbound->fresh()->is_public);
        $this->assertFalse($inbound->fresh()->is_visible_in_connect);
        $this->assertSame(42, $inbound->fresh()->external_id);
        $this->assertSame($originalParams, $inbound->fresh()->params);
        $this->get(route('servers.connect-items', $server))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('items.0.entity_id', $inbound->id));
        $inbound->delete();
        $this->get(route('inbound-settings.edit', $inbound))->assertNotFound();
    }

    public function test_typed_source_validation_and_uri_draft_preview(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'is_active' => true]);
        $source = $this->source('Feed');
        $body = $this->configurationPayload($source);
        $this->actingAs($admin)->postJson(route('xray-custom-configs.store'), [...$body, 'configuration_type' => 'proxy'])
            ->assertUnprocessable()->assertJsonValidationErrors('configuration_type');
        $this->postJson(route('xray-custom-configs.store'), [...$body, 'base_settings_json' => '{"routing":{"domainStrategy":"AsIs"}}'])
            ->assertUnprocessable()->assertJsonValidationErrors('output_format');
        $this->postJson(route('xray-custom-configs.preview-draft'), $body)->assertOk()
            ->assertJsonPath('format', 'uri')->assertJsonPath('content', fn ($value) => str_contains($value, '@example.test:443'))
            ->assertJsonPath('protocols', ['vless'])
            ->assertJsonPath('profiles.0.protocols', ['vless'])->assertJsonCount(1, 'profiles')
            ->assertJsonMissingPath('profiles.0.uri');
        $this->post(route('xray-custom-configs.store'), $body)->assertRedirect()->assertSessionHasNoErrors();
        $profile = XrayCustomConfig::query()->where('slug', 'typed-feed')->sole();
        $this->assertSame('uri', $profile->output_format);
        $this->assertFalse($profile->include_in_legacy);
        $this->assertSame([$source->id], $profile->external_subscription_ids);
    }

    public function test_selected_uri_profile_preview_and_delivery_share_format_access_and_dynamic_feed(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'is_active' => true]);
        $user = User::factory()->create(['is_active' => true, 'balance' => 0, 'uuid' => fake()->uuid()]);
        $source = $this->source('Feed');
        $group = ConfigGroup::query()->create(['name' => 'Social']);
        $profile = XrayCustomConfig::query()->create([
            'name' => 'URI profile', 'slug' => 'uri-profile', 'configuration_type' => 'external_subscription',
            'output_format' => 'uri', 'external_subscription_ids' => [$source->id], 'is_active' => true,
            'is_public' => true, 'is_free' => true,
        ]);
        $profile->configGroups()->attach($group);
        $other = $this->source('Other');
        $payload = [
            'name' => 'URI test', 'slug' => 'uri-test', 'kind' => 'connect', 'format' => 'uri',
            'is_active' => true, 'requires_user_token' => true, 'show_expired_placeholder' => false,
            'audience' => 'user', 'user_id' => $user->id,
            'items' => [
                ['source_type' => 'xray_custom_config', 'source_id' => $profile->id, 'sort_order' => 0],
                ['source_type' => 'external_subscription', 'source_id' => $other->id, 'sort_order' => 1],
            ],
        ];
        $this->actingAs($admin)->postJson(route('subscription-types.preview-draft'), $payload)
            ->assertOk()->assertJsonCount(2, 'profiles')->assertJsonPath('profiles.0.category', 'Social');
        $this->post(route('subscription-types.store'), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $type = SubscriptionType::query()->where('slug', 'uri-test')->sole();
        $url = route('subscription-types.show', ['subscriptionType' => $type->slug, 'token' => $user->uuid]);
        $output = base64_decode($this->get($url)->assertOk()->getContent(), true);
        $this->assertStringContainsString('#Feed', $output);
        $this->assertStringContainsString('#Other', $output);
        $this->assertLessThan(strpos($output, '#Other'), strpos($output, '#Feed'));
        $profile->update(['is_public' => false]);
        $output = base64_decode($this->get($url)->assertOk()->getContent(), true);
        $this->assertStringNotContainsString('#Feed', $output);
        $profile->userAssignments()->create(['user_id' => $user->id]);
        $source->configs()->delete();
        $this->addNode($source, 'new.example.test');
        $output = base64_decode($this->get($url)->assertOk()->getContent(), true);
        $this->assertStringContainsString('@new.example.test:', $output);
        $this->postJson(route('subscription-types.preview-draft'), [...$payload, 'format' => 'json'])
            ->assertUnprocessable()->assertJsonValidationErrors('items.0.source_type');
        $this->postJson(route('subscription-types.preview-draft'), [...$payload, 'requires_user_token' => false])
            ->assertUnprocessable()->assertJsonValidationErrors('items.0.source_type');
    }

    public function test_json_profile_uses_selected_shared_routing_and_is_only_published_when_selected(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'is_active' => true]);
        $user = User::factory()->create(['uuid' => fake()->uuid(), 'is_active' => true, 'balance' => 0]);
        User::factory()->create(['is_health_check_user' => true]);
        $source = $this->source('Feed');
        $routing = XrayRouting::query()->create([
            'name' => 'Profile rule', 'outbound' => null, 'is_active' => true,
            'rules' => [['type' => 'field', 'domain' => ['domain:fixture.test'], 'outboundTag' => 'block']],
        ]);
        $payload = [...$this->configurationPayload($source), 'output_format' => 'json', 'site_routing_ids' => [$routing->id]];
        $this->actingAs($admin)->postJson(route('xray-custom-configs.preview-draft'), $payload)
            ->assertOk()->assertJsonPath('content.0.routing.rules.0.domain', ['domain:fixture.test'])
            ->assertJsonPath('protocols', ['vless'])->assertJsonPath('profiles.0.protocols', ['vless']);
        $this->post(route('xray-custom-configs.store'), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $profile = XrayCustomConfig::query()->where('slug', 'typed-feed')->sole();
        $this->assertSame([$routing->id], $profile->siteRoutings()->pluck('xray_routings.id')->all());
        $this->post(route('xray-custom-configs.store'), [...$payload, 'configuration_type' => 'custom', 'slug' => 'new-custom'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse(XrayCustomConfig::query()->where('slug', 'new-custom')->sole()->include_in_legacy);
        $legacy = app(UserSubscriptionService::class)->buildConnectV2($user)->content;
        $this->assertStringNotContainsString('domain:fixture.test', $legacy);

        $subscriptionPayload = [
            'name' => 'JSON test', 'slug' => 'json-test', 'kind' => 'connect_v2', 'format' => 'json',
            'is_active' => true, 'requires_user_token' => true, 'show_expired_placeholder' => false,
            'audience' => 'user', 'user_id' => $user->id,
            'items' => [['source_type' => 'xray_custom_config', 'source_id' => $profile->id, 'sort_order' => 0]],
        ];
        $preview = $this->postJson(route('subscription-types.preview-draft'), $subscriptionPayload)->assertOk();
        $this->post(route('subscription-types.store'), $subscriptionPayload)->assertRedirect()->assertSessionHasNoErrors();
        $type = SubscriptionType::query()->where('slug', 'json-test')->sole();
        $this->get(route('subscription-types.show', ['subscriptionType' => $type->slug, 'token' => $user->uuid]))
            ->assertOk()->assertContent($preview->json('content'))
            ->assertJsonPath('0.routing.rules.0.outboundTag', 'block');
    }

    public function test_inbound_selection_does_not_accidentally_include_proxy_and_preserve_json_keeps_source_routing(): void
    {
        $direct = new NormalizedNode('direct', 'Direct', 0, 0, 'vless', 'tcp', 'vless://test@example.test:443', 1, 1, 'local', 'Direct', ['xray_inbound_id' => 7]);
        $proxy = new NormalizedNode('proxy', 'Proxy', 0, 0, 'vless', 'tcp', 'vless://test@example.test:443', 1, 2, 'local', 'Proxy', ['xray_inbound_id' => 7, 'proxy_id' => 9]);
        $selector = new ConfigurationSourceSelector;
        $inbound = new XrayCustomConfig(['configuration_type' => 'inbound', 'xray_inbound_ids' => [7]]);
        $this->assertSame([$direct], $selector->select([$direct, $proxy], $inbound));
        $proxyProfile = new XrayCustomConfig(['configuration_type' => 'proxy', 'proxy_ids' => [9]]);
        $this->assertSame([$proxy], $selector->select([$direct, $proxy], $proxyProfile));

        $routing = ['domainStrategy' => 'AsIs', 'rules' => [['type' => 'field', 'domain' => ['domain:fixture.test'], 'outboundTag' => 'direct']]];
        $node = new NormalizedNode('feed', 'Feed', 0, 0, 'vless', 'tcp', 'vless://test@example.test:443', 2, 3, 'external_subscription', 'Feed', [
            'external_subscription_id' => 11,
            'json_profile' => ['routing' => $routing, 'dns' => ['servers' => ['192.0.2.53']], 'outbounds' => []],
        ]);
        $profile = new XrayCustomConfig(['configuration_type' => 'external_subscription', 'external_subscription_ids' => [11], 'preserve_source_json' => true]);
        $profile->setRelation('configGroups', collect());
        $profile->setRelation('outboundGroups', collect());
        $result = app(ConnectJsonBuilder::class)->buildForCustomConfig([$node], $profile);
        $json = json_decode($result->content, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($routing, $json[0]['routing']);
        $this->assertSame(['servers' => ['192.0.2.53']], $json[0]['dns']);
    }

    private function source(string $name): VlessExternalSubscription
    {
        $source = VlessExternalSubscription::query()->create([
            'name' => $name, 'connect_name_prefix' => $name, 'type' => 'direct',
            'source_url' => 'vless://'.fake()->uuid().'@example.test:443?type=tcp',
            'is_free' => true, 'is_active' => true, 'is_ready' => true,
        ]);
        $this->addNode($source, 'example.test');

        return $source;
    }

    private function addNode(VlessExternalSubscription $source, string $host): void
    {
        $source->configs()->create([
            'config_key' => fake()->uuid(), 'name' => $source->name, 'normalized_name' => strtolower($source->name),
            'protocol' => 'vless', 'url' => 'vless://'.fake()->uuid().'@'.$host.':443?type=tcp',
            'sort_order' => 0,
        ]);
    }

    private function configurationPayload(VlessExternalSubscription $source): array
    {
        return [
            'configuration_type' => 'external_subscription', 'output_format' => 'uri',
            'name' => 'Typed feed', 'slug' => 'typed-feed', 'xray_inbound_ids' => [], 'proxy_ids' => [],
            'external_subscription_config_ids' => [], 'external_subscription_ids' => [$source->id],
            'site_routing_ids' => [], 'base_settings_json' => '{}', 'outbound_groups_json' => '[]',
            'is_active' => true, 'is_public' => true, 'is_free' => true, 'sort_order' => 0,
        ];
    }
}
