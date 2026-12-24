<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Proxy;
use App\Models\Server;
use App\Models\User;
use App\Models\VlessExternalSubscription;
use App\Models\XrayInbound;
use App\Services\Subscriptions\ConfigurationConnectionLabels;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class ConfigurationConnectionLabelsTest extends TestCase
{
    use RefreshDatabase;

    public function test_form_describes_inbounds_proxies_and_external_nodes_without_credentials(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'is_active' => true]);
        $server = Server::query()->create([
            'name' => 'Fixture server', 'ip' => '192.0.2.1', 'code' => 'TEST', 'type' => Server::TYPE_VLESS, 'is_active' => true,
        ]);
        $inbound = XrayInbound::query()->create([
            'server_id' => $server->id, 'external_id' => 81, 'is_active' => true, 'is_public' => true,
            'params' => [
                'protocol' => 'vless', 'remark' => 'Fixture inbound',
                'streamSettings' => json_encode(['network' => 'xhttp', 'security' => 'reality', 'realitySettings' => ['privateKey' => 'PRIVATE-FIXTURE-SENTINEL']], JSON_THROW_ON_ERROR),
            ],
        ]);
        $proxy = Proxy::query()->create([
            'name' => 'Fixture proxy', 'server_id' => $server->id, 'xray_inbound_id' => $inbound->id, 'is_ready' => true,
        ]);
        $source = $this->external();
        $this->actingAs($admin)->get(route('xray-custom-configs.create'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('XrayCustomConfigs/Form')
                ->where('targets.servers.0.xray_inbounds.0.connection_labels', ['VLESS · Reality · XHTTP'])
                ->where('targets.proxies.0.id', $proxy->id)
                ->where('targets.proxies.0.connection_labels', ['VLESS · Reality · XHTTP'])
                ->where('targets.external_subscriptions.0.id', $source->id)
                ->where('targets.external_subscriptions.0.configs.0.connection_labels', ['VLESS · Reality · XHTTP', 'Trojan · TLS · TCP'])
                ->where('targets.external_subscriptions.0.configs.0.uri_connection_labels', ['VLESS · Reality · XHTTP'])
                ->where('targets.external_subscriptions.0.connection_labels', ['VLESS · Reality · XHTTP', 'Trojan · TLS · TCP'])
                ->where('targets.external_subscriptions.0.uri_connection_labels', ['VLESS · Reality · XHTTP'])
                ->missing('targets.servers.0.xray_inbounds.0.params')
                ->missing('targets.external_subscriptions.0.configs.0.url')
                ->missing('targets.external_subscriptions.0.configs.0.json'))
            ->assertDontSee('PRIVATE-FIXTURE-SENTINEL');
    }

    public function test_preview_labels_reflect_actual_mixed_json_and_uri_formats(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'is_active' => true]);
        $source = $this->external();
        $body = [
            'name' => 'Fixture labels', 'slug' => 'fixture-labels', 'configuration_type' => 'external_subscription',
            'output_format' => 'json', 'preserve_source_json' => true,
            'external_subscription_ids' => [$source->id], 'external_subscription_config_ids' => [],
            'xray_inbound_ids' => [], 'proxy_ids' => [], 'site_routing_ids' => [],
            'base_settings_json' => '{}', 'outbound_groups_json' => '[]', 'is_active' => true, 'is_free' => true,
            'is_public' => true, 'sort_order' => 0,
        ];
        $result = $this->actingAs($admin)->postJson(route('xray-custom-configs.preview-draft'), $body)
            ->assertOk()->assertJsonCount(1, 'profiles')
            ->assertJsonPath('profiles.0.connection_labels', ['VLESS · Reality · XHTTP', 'Trojan · TLS · TCP'])
            ->assertJsonPath('connection_labels', ['VLESS · Reality · XHTTP', 'Trojan · TLS · TCP']);
        $this->assertStringNotContainsString('PRIVATE-FIXTURE-SENTINEL', json_encode($result->json('profiles'), JSON_THROW_ON_ERROR));

        $this->postJson(route('xray-custom-configs.preview-draft'), [...$body, 'output_format' => 'uri', 'preserve_source_json' => false])
            ->assertOk()->assertJsonCount(1, 'profiles')
            ->assertJsonPath('profiles.0.connection_labels', ['VLESS · Reality · XHTTP'])
            ->assertJsonPath('connection_labels', ['VLESS · Reality · XHTTP']);
    }

    public function test_unknown_transport_and_security_values_are_never_copied_into_labels(): void
    {
        $labels = ConfigurationConnectionLabels::forJsonProfile(['outbounds' => [
            ['protocol' => 'vless', 'streamSettings' => ['network' => 'PRIVATE-FIXTURE-SENTINEL', 'security' => 'PRIVATE-FIXTURE-SENTINEL']],
            ['protocol' => 'freedom', 'streamSettings' => ['network' => 'tcp']],
            ['protocol' => 'wireguard', 'settings' => ['amnezia' => ['jc' => 1]]],
            ['protocol' => 'PRIVATE-FIXTURE-SENTINEL'],
        ]]);
        $this->assertSame(['VLESS', 'AmneziaWG'], $labels);
        $this->assertSame(['VLESS'], ConfigurationConnectionLabels::forUri('vless://test@example.test:443?security=PRIVATE-FIXTURE-SENTINEL&type=PRIVATE-FIXTURE-SENTINEL'));
        $this->assertSame(['VLESS · TLS · WebSocket'], ConfigurationConnectionLabels::forUri('vless://test@example.test:443?security=tls&type=ws'));
        $this->assertSame(['VMess · TLS · WebSocket'], ConfigurationConnectionLabels::forUri('vmess://'.base64_encode('{"net":"ws","tls":"tls","id":"PRIVATE-FIXTURE-SENTINEL"}')));
    }

    private function external(): VlessExternalSubscription
    {
        $uri = 'vless://'.fake()->uuid().'@example.test:443?type=xhttp&security=reality';
        $source = VlessExternalSubscription::query()->create([
            'name' => 'Fixture external', 'type' => 'direct', 'source_url' => $uri, 'is_free' => true, 'is_active' => true, 'is_ready' => true,
        ]);
        $source->configs()->create([
            'config_key' => fake()->uuid(), 'name' => 'Mixed fixture', 'normalized_name' => 'mixed fixture',
            'protocol' => 'vless', 'url' => $uri, 'sort_order' => 0,
            'json' => ['outbounds' => [
                ['protocol' => 'vless', 'tag' => 'first', 'streamSettings' => ['network' => 'xhttp', 'security' => 'reality']],
                ['protocol' => 'trojan', 'tag' => 'second', 'streamSettings' => ['network' => 'tcp', 'security' => 'tls'], 'settings' => ['password' => 'PRIVATE-FIXTURE-SENTINEL']],
                ['protocol' => 'freedom', 'tag' => 'direct'],
            ]],
        ]);

        return $source;
    }
}
