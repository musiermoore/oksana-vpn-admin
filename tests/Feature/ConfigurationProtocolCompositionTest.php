<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\SubscriptionType;
use App\Models\User;
use App\Models\VlessExternalSubscription;
use App\Models\XrayCustomConfig;
use App\Services\Subscriptions\ConfigurationProtocol;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ConfigurationProtocolCompositionTest extends TestCase
{
    use RefreshDatabase;

    public function test_combines_current_feed_and_persists_protocol_filter_in_delivery(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'is_active' => true]);
        $user = User::factory()->create(['uuid' => fake()->uuid(), 'is_active' => true, 'balance' => 0]);
        User::factory()->create(['is_health_check_user' => true]);
        $source = $this->source();
        $body = [...$this->payload($source), 'protocols' => ['VLESS'], 'external_mode' => 'combined'];
        $this->actingAs($admin)->post(route('xray-custom-configs.store'), $body)
            ->assertRedirect()->assertSessionHasNoErrors();

        $config = XrayCustomConfig::query()->where('slug', 'filtered-feed')->sole();
        $this->assertSame(['vless'], $config->protocols);
        $this->assertSame('combined', $config->external_mode);
        $this->postJson(route('xray-custom-configs.preview-draft'), [...$body, 'slug' => 'filtered-draft'])
            ->assertOk()->assertJsonCount(1, 'content')
            ->assertJsonPath('content.0.routing.balancers.0.tag', 'external-pool')
            ->assertJsonPath('content.0.routing.rules.0.balancerTag', 'external-pool')
            ->assertJsonCount(3, 'content.0.outbounds');

        $subscription = [
            'name' => 'Filtered JSON', 'slug' => 'filtered-json', 'kind' => 'connect_v2', 'format' => 'json',
            'is_active' => true, 'requires_user_token' => true, 'show_expired_placeholder' => false,
            'audience' => 'user', 'user_id' => $user->id,
            'items' => [['source_type' => 'xray_custom_config', 'source_id' => $config->id, 'sort_order' => 0]],
        ];
        $this->post(route('subscription-types.store'), $subscription)->assertRedirect()->assertSessionHasNoErrors();
        $type = SubscriptionType::query()->where('slug', 'filtered-json')->sole();
        $url = route('subscription-types.show', ['subscriptionType' => $type->slug, 'token' => $user->uuid]);
        $this->get($url)->assertOk()->assertJsonCount(1)->assertJsonCount(3, '0.outbounds');
        $this->node($source, 'vless', 'next.example.test');
        $this->get($url)->assertOk()->assertJsonCount(1)->assertJsonCount(4, '0.outbounds');
        $this->assertSame(['vless'], ConfigurationProtocol::forJsonProfile($this->get($url)->json('0')));
    }

    public function test_per_node_filter_and_incompatible_modes(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'is_active' => true]);
        User::factory()->create(['is_health_check_user' => true]);
        $source = $this->source();
        $body = [...$this->payload($source), 'protocols' => ['trojan']];
        $this->actingAs($admin)->postJson(route('xray-custom-configs.preview-draft'), $body)
            ->assertOk()->assertJsonCount(1, 'content')->assertJsonPath('content.0.outbounds.0.protocol', 'trojan');
        $this->postJson(route('xray-custom-configs.preview-draft'), [...$body, 'output_format' => 'uri'])
            ->assertOk()->assertJsonPath('content', fn ($value) => str_contains($value, 'trojan://') && ! str_contains($value, 'vless://'));
        $this->postJson(route('xray-custom-configs.store'), [...$body, 'output_format' => 'uri', 'external_mode' => 'combined'])
            ->assertUnprocessable()->assertJsonValidationErrors('external_mode');
        $this->postJson(route('xray-custom-configs.store'), [...$body, 'external_mode' => 'combined', 'preserve_source_json' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('external_mode');
        $this->postJson(route('xray-custom-configs.store'), [...$body, 'outbound_groups_json' => '[{"strategy":"roundRobin"}]'])
            ->assertUnprocessable()->assertJsonValidationErrors('outbound_groups_json');
    }

    public function test_mixed_stored_json_is_not_flattened_or_incorrectly_matched(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'is_active' => true]);
        User::factory()->create(['is_health_check_user' => true]);
        $source = $this->source();
        $source->configs()->delete();
        $node = $this->node($source, 'vless', 'mixed.example.test');
        $node->update(['json' => ['outbounds' => [
            ['protocol' => 'vless', 'tag' => 'proxy', 'settings' => []],
            ['protocol' => 'trojan', 'tag' => 'second', 'settings' => []],
            ['protocol' => 'freedom', 'tag' => 'direct'],
        ]]]);
        $body = $this->payload($source);
        $this->actingAs($admin)->postJson(route('xray-custom-configs.preview-draft'), [...$body, 'preserve_source_json' => true, 'protocols' => ['vless']])
            ->assertOk()->assertJsonCount(0, 'content');
        $this->postJson(route('xray-custom-configs.preview-draft'), [...$body, 'preserve_source_json' => true, 'protocols' => ['vless', 'trojan']])
            ->assertOk()->assertJsonCount(1, 'content')->assertJsonCount(3, 'content.0.outbounds');
        $this->postJson(route('xray-custom-configs.preview-draft'), [...$body, 'external_mode' => 'combined'])
            ->assertOk()->assertJsonCount(0, 'content')->assertJsonCount(1, 'warnings');
    }

    private function source(): VlessExternalSubscription
    {
        $source = VlessExternalSubscription::query()->create([
            'name' => 'Mixed fixture', 'connect_name_prefix' => 'Fixture', 'type' => 'direct',
            'source_url' => 'vless://'.fake()->uuid().'@example.test:443?type=tcp',
            'is_free' => true, 'is_active' => true, 'is_ready' => true,
        ]);
        $this->node($source, 'vless', 'a.example.test');
        $this->node($source, 'trojan', 'b.example.test');

        return $source;
    }

    private function node(VlessExternalSubscription $source, string $protocol, string $host): \App\Models\VlessExternalSubscriptionConfig
    {
        return $source->configs()->create([
            'config_key' => fake()->uuid(), 'name' => $host, 'normalized_name' => $host, 'protocol' => $protocol,
            'url' => $protocol.'://'.fake()->uuid().'@'.$host.':443?type=tcp',
            'sort_order' => 0,
        ]);
    }

    private function payload(VlessExternalSubscription $source): array
    {
        return [
            'configuration_type' => 'external_subscription', 'output_format' => 'json', 'external_mode' => 'per_node',
            'name' => 'Filtered feed', 'slug' => 'filtered-feed', 'xray_inbound_ids' => [], 'proxy_ids' => [],
            'external_subscription_config_ids' => [], 'external_subscription_ids' => [$source->id],
            'site_routing_ids' => [], 'base_settings_json' => '{}', 'outbound_groups_json' => '[]',
            'is_active' => true, 'is_public' => true, 'is_free' => true, 'sort_order' => 0,
        ];
    }
}
