<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Proxy;
use App\Models\Server;
use App\Models\User;
use App\Models\VlessExternalSubscription;
use App\Models\XrayInbound;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class NetworkSourceModalTest extends TestCase
{
    use RefreshDatabase;

    public function test_proxy_modal_reuses_form_data_and_validation_and_returns_created_source(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $server = Server::query()->create([
            'name' => 'Fixture server',
            'code' => 'TEST',
            'ip' => '192.0.2.1',
            'type' => Server::TYPE_VLESS,
        ]);
        $inbound = XrayInbound::query()->create([
            'server_id' => $server->id,
            'external_id' => 33,
            'is_active' => true,
            'is_public' => true,
            'params' => ['protocol' => 'vless', 'remark' => 'Test node', 'port' => 443],
        ]);

        $this->getJson(route('proxies.create'))->assertOk()
            ->assertJsonPath('mode', 'create')
            ->assertJsonPath('submit_url', route('proxies.store'))
            ->assertJsonPath('inbound_options_by_server.'.$server->id.'.0.value', 33);
        $payload = [
            'name' => 'Modal proxy',
            'hosts' => [['host' => 'proxy.example.test', 'port' => 443, 'sort' => 0, 'is_active' => true]],
            'server_id' => $server->id,
            'inbound_id' => 33,
            'is_https' => true,
            'is_ready' => false,
            'hide_main_node_name' => false,
            'is_visible_in_connect' => false,
            'is_visible_in_connect_v2' => false,
        ];

        $this->postJson(route('proxies.store'), $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('hosts.0.proxy_server_id');
        $this->assertDatabaseMissing('proxies', ['name' => 'Modal proxy']);

        $payload['hosts'][0]['proxy_server_id'] = $server->id;
        $id = $this->postJson(route('proxies.store'), $payload)
            ->assertCreated()->assertJsonPath('name', 'Modal proxy')->json('id');
        $proxy = Proxy::query()->findOrFail($id);
        $this->assertSame($inbound->id, $proxy->xray_inbound_id);
        $this->assertSame($server->id, $proxy->hosts()->sole()->proxy_server_id);
        $this->assertFalse($proxy->is_visible_in_connect);
        $this->assertFalse($proxy->is_visible_in_connect_v2);
        $this->get(route('proxies.create'))->assertInertia(fn (Assert $page) => $page->component('Proxies/Form'));
    }

    public function test_external_subscription_modal_reuses_options_and_returns_synchronized_source(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Http::preventStrayRequests();
        $this->getJson(route('vless-external-subscriptions.create'))->assertOk()
            ->assertJsonPath('mode', 'create')
            ->assertJsonPath('submit_url', route('vless-external-subscriptions.store'))
            ->assertJsonPath('preview_url', route('vless-external-subscriptions.preview'))
            ->assertJsonStructure(['types', 'source_formats', 'geodata', 'groups']);

        $payload = [
            'name' => 'Modal external',
            'type' => 'direct',
            'source_format' => 'direct',
            'source_url' => 'vless://11111111-1111-4111-8111-111111111111@example.test:443?type=tcp#Test',
            'geodata_source' => 'source',
            'include_in_main_subscription' => false,
            'include_in_whitelist' => false,
            'include_in_connect_v2' => false,
            'is_free' => false,
            'is_active' => true,
            'is_ready' => true,
        ];
        $this->postJson(route('vless-external-subscriptions.store'), [...$payload, 'source_url' => ''])
            ->assertUnprocessable()->assertJsonValidationErrors('source_url');
        $this->assertDatabaseMissing('vless_external_subscriptions', ['name' => 'Modal external']);

        $id = $this->postJson(route('vless-external-subscriptions.store'), $payload)
            ->assertCreated()->assertJsonPath('name', 'Modal external')->assertJsonPath('syncError', null)->json('id');
        $source = VlessExternalSubscription::query()->findOrFail($id);
        $this->assertSame('vless', $source->configs()->sole()->protocol);
        $this->assertNotNull($source->last_synced_at);
        $this->assertFalse($source->include_in_whitelist);
        $this->assertFalse($source->include_in_connect_v2);
        $this->assertFalse($source->health_check_enabled);
        $update = route('vless-external-subscriptions.update', $source);
        $this->patch($update, [...$payload, 'health_check_enabled' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($source->fresh()->health_check_enabled);
        $this->get(route('vless-external-subscriptions.edit', $source))
            ->assertInertia(fn (Assert $page) => $page->where('subscription.health_check_enabled', true));
        $this->patch($update, [...$payload, 'health_check_enabled' => false])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse($source->fresh()->health_check_enabled);
        $this->get(route('vless-external-subscriptions.create'))
            ->assertInertia(fn (Assert $page) => $page->component('VlessExternalSubscriptions/Form'));
    }

    public function test_external_modal_returns_the_created_id_even_if_synchronization_fails(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Http::fake(['https://feed.example.test/*' => Http::response('Unavailable', 503)]);
        $result = $this->postJson(route('vless-external-subscriptions.store'), [
            'name' => 'Offline external',
            'type' => 'subscription',
            'source_format' => 'direct',
            'source_url' => 'https://feed.example.test/list',
            'geodata_source' => 'source',
            'include_in_main_subscription' => false,
            'include_in_whitelist' => false,
            'include_in_connect_v2' => false,
            'is_free' => false,
            'is_active' => true,
            'is_ready' => true,
        ])->assertCreated();
        $source = VlessExternalSubscription::query()->findOrFail($result->json('id'));

        $this->assertNotNull($result->json('syncError'));
        $this->assertNotNull($source->last_sync_error);
        $this->assertSame(0, $source->configs()->count());
        $this->assertSame(1, VlessExternalSubscription::query()->where('name', 'Offline external')->count());
    }
}
