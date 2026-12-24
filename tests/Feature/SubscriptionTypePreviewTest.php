<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ConfigGroup;
use App\Models\Proxy;
use App\Models\Server;
use App\Models\VlessConfig;
use App\Models\XrayInbound;
use App\Models\SubscriptionType;
use App\Models\User;
use App\Models\VlessExternalSubscription;
use App\Models\XrayCustomConfig;
use App\Services\Crud\VlessConfigCrudService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class SubscriptionTypePreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_catalog_offers_external_subscriptions_and_profiles_without_adding_unselected_sources(): void
    {
        User::factory()->create(['is_health_check_user' => true, 'is_active' => true]);
        $existing = $this->createSource('Existing source', true);
        $newRawSource = $this->createSource('Not assigned raw source', true);
        $profile = $this->createCustomConfig($newRawSource, true);
        Server::query()->create(['name' => 'Unselected server', 'code' => 'RAW', 'ip' => '192.0.2.2', 'is_active' => true, 'type' => Server::TYPE_VLESS]);
        $this->actingAs($this->createUser(isAdmin: true));

        $this->get(route('subscription-types.create'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('SubscriptionTypes/Create')
                ->has('catalog', 3)->where('catalog.0.source_type', 'external_subscription')
                ->where('catalog.0.source_id', $existing->id)
                ->where('catalog.1.source_type', 'external_subscription')->where('catalog.1.source_id', $newRawSource->id)
                ->where('catalog.2.source_type', 'xray_custom_config')->where('catalog.2.source_id', $profile->id));

        $payload = $this->typePayload([$this->sourceItem($existing, 0)]);
        $this->post(route('subscription-types.store'), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $type = SubscriptionType::query()->where('slug', $payload['slug'])->sole();
        $this->get(route('subscription-types.edit', $type))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('SubscriptionTypes/Edit')
                ->has('type.items', 1)->where('type.items.0.source_id', $existing->id)
                ->has('catalog', 3)->where('catalog.0.source_type', 'external_subscription')
                ->where('catalog.0.source_id', $existing->id)
                ->where('catalog.1.source_id', $newRawSource->id)
                ->where('catalog.2.source_type', 'xray_custom_config')->where('catalog.2.source_id', $profile->id));
        $this->getJson(route('subscription-types.show', $type->slug))->assertOk()
            ->assertJsonCount(1)->assertJsonPath('0.remarks', 'Existing source');
        $payload['items'][] = $this->sourceItem($newRawSource, 1);
        $this->put(route('subscription-types.update', $type), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->getJson(route('subscription-types.show', $type->slug))->assertOk()
            ->assertJsonCount(2)->assertJsonPath('1.remarks', 'Not assigned raw source');
        $payload['items'] = [$payload['items'][0]];

        $payload['requires_user_token'] = true;
        $payload['items'][0]['is_enabled'] = false;
        $payload['items'][0]['is_free'] = true;
        $payload['items'][] = ['source_type' => 'xray_custom_config', 'source_id' => $profile->id, 'sort_order' => 1];
        $this->put(route('subscription-types.update', $type), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->get(route('subscription-types.edit', $type))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('type.items', 2)
                ->where('type.items.0.source_type', 'external_subscription')->where('type.items.0.source_id', $existing->id)
                ->where('type.items.0.is_enabled', false)->where('type.items.0.is_free', true)
                ->where('type.items.1.source_type', 'xray_custom_config')->where('type.items.1.source_id', $profile->id));

        $payload['items'] = [$payload['items'][1]];
        $this->put(route('subscription-types.update', $type), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->get(route('subscription-types.edit', $type))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('type.items', 1)->has('catalog', 3)
                ->where('type.items.0.source_type', 'xray_custom_config')
                ->where('catalog.1.source_id', $newRawSource->id)
                ->where('catalog.2.source_id', $profile->id));
    }

    public function test_preview_uses_draft_order_and_client_metadata_with_the_exact_json_output(): void
    {
        $first = $this->createSource('First', true);
        $second = $this->createSource('Second', false);
        $group = ConfigGroup::query()->create(['name' => 'Streaming']);
        $group->externalSubscriptions()->attach($first);

        $payload = $this->typePayload([
            $this->sourceItem($second, 1, true),
            $this->sourceItem($first, 0),
        ]);
        $this->actingAs($this->createUser(isAdmin: true));

        $preview = $this->postJson(route('subscription-types.preview-draft'), $payload)
            ->assertOk()
            ->assertJsonPath('profiles.0.name', 'First')
            ->assertJsonPath('profiles.0.category', 'Streaming')
            ->assertJsonPath('profiles.0.subtitle', 'About First')
            ->assertJsonPath('profiles.1.name', 'Second')
            ->assertJsonCount(2, 'profiles');

        $json = $preview->json('json');
        $this->assertSame($preview->json('content'), $json);
        $this->assertSame(['First', 'Second'], array_column(json_decode($json, true, flags: JSON_THROW_ON_ERROR), 'remarks'));

        $this->post(route('subscription-types.store'), $payload)->assertRedirect();
        $type = SubscriptionType::query()->where('slug', $payload['slug'])->firstOrFail();
        $this->assertTrue($type->items()->where('source_id', $second->id)->firstOrFail()->is_free);
        $this->assertFalse($second->refresh()->is_free);

        $this->get(route('subscription-types.show', $type->slug))->assertOk()->assertContent($json);

        $payload['items'][0]['is_free'] = false;
        $this->putJson(route('subscription-types.update', $type), $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.source_id');

        unset($payload['items'][1]['is_free']);
        $payload['items'] = [$payload['items'][1]];
        $this->put(route('subscription-types.update', $type), $payload)
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertFalse($type->items()->sole()->is_free);
    }

    public function test_uri_preview_keeps_the_profile_list_and_provides_xray_json(): void
    {
        $source = $this->createSource('URI example', true);
        $payload = $this->typePayload([$this->sourceItem($source, 0)]);
        $payload['format'] = 'uri';

        $preview = $this->actingAs($this->createUser(isAdmin: true))
            ->postJson(route('subscription-types.preview-draft'), $payload)
            ->assertOk()
            ->assertJsonPath('profiles.0.name', 'URI example')
            ->assertJsonPath('profiles.0.subtitle', 'About URI example');

        $this->assertSame('URI example', json_decode($preview->json('json'), true, flags: JSON_THROW_ON_ERROR)[0]['remarks']);
        $this->assertStringEndsWith('#URI%20example', $preview->json('readable_content'));
    }

    public function test_free_overrides_allow_inactive_users_to_receive_selected_external_and_public_custom_profiles(): void
    {
        $nativeFree = $this->createSource('Native free', true);
        $markedFree = $this->createSource('Marked free', false);
        $paid = $this->createSource('Paid', false);
        $public = $this->createCustomConfig($nativeFree, true);
        $private = $this->createCustomConfig($nativeFree, false);
        $category = ConfigGroup::query()->create(['name' => 'Custom profiles']);
        $category->xrayCustomConfigs()->attach($public);

        $payload = $this->typePayload([
            $this->sourceItem($paid, 0),
            $this->sourceItem($markedFree, 1, true),
            ['source_type' => 'xray_custom_config', 'source_id' => $public->id, 'sort_order' => 2, 'is_free' => true],
            ['source_type' => 'xray_custom_config', 'source_id' => $private->id, 'sort_order' => 3, 'is_free' => true],
        ]);
        $user = $this->createUser();
        $payload['requires_user_token'] = true;
        $payload['audience'] = 'user';
        $payload['user_id'] = $user->id;

        $this->actingAs($this->createUser(isAdmin: true))
            ->postJson(route('subscription-types.preview-draft'), $payload)
            ->assertOk()
            ->assertJsonPath('user.has_active_access', false)
            ->assertJsonPath('profiles.0.name', 'Marked free')
            ->assertJsonPath('profiles.1.category', 'Custom profiles')
            ->assertJsonPath('profiles.1.subtitle', 'Custom subtitle')
            ->assertJsonCount(2, 'profiles');

        $health = $this->createUser();
        $health->forceFill(['is_health_check_user' => true])->save();
        $existingOwner = $this->createUser();
        $private->userAssignments()->create(['user_id' => $existingOwner->id]);
        $this->post(route('subscription-types.store'), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('xray_custom_config_user', ['xray_custom_config_id' => $public->id, 'user_id' => $health->id]);
        $this->assertDatabaseHas('xray_custom_config_user', ['xray_custom_config_id' => $private->id, 'user_id' => $health->id]);
        $this->assertDatabaseHas('xray_custom_config_user', ['xray_custom_config_id' => $private->id, 'user_id' => $existingOwner->id]);
        $this->getJson(route('subscription-types.show', ['subscriptionType' => $payload['slug'], 'token' => $user->uuid]))
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonPath('0.remarks', 'Marked free');
        $this->assertFalse($public->refresh()->is_free);
    }

    public function test_disabled_sources_stay_in_free_composition_but_never_appear_in_its_output(): void
    {
        $external = $this->createSource('Included', true);
        $disabled = $this->createSource('Disabled', true);
        $config = $this->createCustomConfig($external, true);
        $items = [
            $this->sourceItem($external, 0),
            [...$this->sourceItem($disabled, 1), 'is_enabled' => false],
            ['source_type' => 'xray_custom_config', 'source_id' => $config->id, 'sort_order' => 2, 'is_enabled' => false],
        ];
        $payload = $this->typePayload($items);
        $payload['kind'] = SubscriptionType::KIND_CONNECT_FREE;
        $payload['format'] = SubscriptionType::FORMAT_URI;

        $this->actingAs($this->createUser(isAdmin: true))
            ->postJson(route('subscription-types.preview-draft'), $payload)
            ->assertOk()->assertJsonCount(1, 'profiles')->assertJsonPath('profiles.0.name', 'Included');
        $this->post(route('subscription-types.store'), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $type = SubscriptionType::query()->where('slug', $payload['slug'])->firstOrFail();
        $this->assertSame([true, false, false], $type->items->pluck('is_enabled')->all());
        $this->assertDatabaseMissing('xray_custom_config_user', ['xray_custom_config_id' => $config->id]);

        $output = $this->get(route('subscription-types.show', $payload['slug']))->assertOk()->getContent();
        $this->assertStringContainsString('#Included', base64_decode($output, true));
        $this->assertStringNotContainsString('#Disabled', base64_decode($output, true));

        $payload['items'][2]['is_enabled'] = true;
        $this->putJson(route('subscription-types.update', $type), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('items.2.source_type');
        $this->assertFalse($type->fresh()->items->last()->is_enabled);
    }

    public function test_enabling_custom_config_requires_existing_health_check_user(): void
    {
        $external = $this->createSource('Source', true);
        $config = $this->createCustomConfig($external, false);
        $payload = $this->typePayload([
            ['source_type' => 'xray_custom_config', 'source_id' => $config->id, 'sort_order' => 0, 'is_enabled' => true],
        ]);
        $payload['requires_user_token'] = true;

        $this->actingAs($this->createUser(isAdmin: true))
            ->postJson(route('subscription-types.store'), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->assertDatabaseMissing('subscription_types', ['slug' => $payload['slug']]);
        $this->assertDatabaseMissing('xray_custom_config_user', ['xray_custom_config_id' => $config->id]);
    }

    public function test_anonymous_free_json_only_serves_explicitly_published_and_assigned_xray_profiles(): void
    {
        $health = $this->createUser();
        $health->forceFill(['is_health_check_user' => true])->save();
        $shared = $this->createSource('Public shared node', true);
        $paid = $this->createSource('Private paid node', false);
        $publish = $this->createCustomConfig($shared, true);
        $publish->update(['is_free' => true]);
        $private = $this->createCustomConfig($shared, false);
        $private->update(['is_free' => true]);
        $mixed = $publish->replicate();
        $mixed->slug = 'mixed-paid-profile';
        $mixed->external_subscription_ids = [$shared->id, $paid->id];
        $mixed->save();
        $local = $publish->replicate();
        $local->slug = 'local-profile';
        $local->xray_inbound_ids = [12];
        $local->save();
        $customItem = fn (XrayCustomConfig $config, bool $enabled = true): array => [
            'source_type' => 'xray_custom_config', 'source_id' => $config->id,
            'sort_order' => 0, 'is_enabled' => $enabled, 'is_free' => true,
        ];
        $payload = $this->typePayload([$customItem($publish), $customItem($private, false)]);
        $payload['kind'] = SubscriptionType::KIND_CONNECT_FREE;

        $this->actingAs($this->createUser(isAdmin: true))
            ->postJson(route('subscription-types.preview-draft'), $payload)
            ->assertOk()->assertJsonCount(1, 'profiles')->assertJsonPath('profiles.0.name', 'Public shared node');
        $this->post(route('subscription-types.store'), $payload)->assertRedirect()->assertSessionHasNoErrors();

        $type = SubscriptionType::query()->where('slug', $payload['slug'])->firstOrFail();
        $this->assertDatabaseHas('xray_custom_config_user', ['xray_custom_config_id' => $publish->id, 'user_id' => $health->id]);
        $this->assertDatabaseMissing('xray_custom_config_user', ['xray_custom_config_id' => $private->id]);

        $link = route('subscription-types.show', $payload['slug']);
        $this->app['auth']->forgetGuards();
        $this->getJson($link)->assertOk()->assertJsonCount(1)->assertJsonPath('0.remarks', 'Public shared node')
            ->assertDontSee($health->uuid)->assertDontSee('Private paid node')->assertHeaderMissing('subscription-userinfo');

        $this->actingAs($this->createUser(isAdmin: true));
        foreach ([$private, $mixed, $local] as $blocked) {
            $this->putJson(route('subscription-types.update', $type), [...$payload, 'items' => [$customItem($blocked)]])
                ->assertUnprocessable()->assertJsonValidationErrors('items.0.source_id');
        }

        $this->putJson(route('subscription-types.update', $type), [...$payload, 'format' => SubscriptionType::FORMAT_URI])
            ->assertUnprocessable()->assertJsonValidationErrors('items.0.source_type');

        $this->putJson(route('subscription-types.update', $type), [...$payload, 'items' => [
            [...$customItem($publish), 'is_free' => false],
        ]])->assertUnprocessable()->assertJsonValidationErrors('items.0.is_free');

        // A stale association cannot publish a private row even if it is enabled directly.
        $private->userAssignments()->create(['user_id' => $health->id]);
        $type->items()->where('source_id', $private->id)->update(['is_enabled' => true]);
        $this->getJson($link)->assertOk()->assertJsonCount(1);

        $publish->userAssignments()->where('user_id', $health->id)->delete();
        $this->getJson($link)->assertOk()->assertExactJson([]);

        $health->forceFill(['is_health_check_user' => null])->save();
        $this->putJson(route('subscription-types.update', $type), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->getJson($link)->assertOk()->assertExactJson([]);
    }

    public function test_free_service_account_publishes_only_selected_proxies_and_never_probe_credentials(): void
    {
        $service = new User(['name' => 'Dedicated Free', 'is_active' => true]);
        $service->forceFill(['is_free_source_user' => true])->save();
        $ordinary = $this->createUser();
        $health = $this->createUser();
        $health->forceFill(['is_health_check_user' => true])->save();
        $server = Server::query()->create([
            'name' => 'Local fixture', 'code' => 'FIX', 'ip' => '192.0.2.1', 'is_active' => true, 'type' => Server::TYPE_VLESS,
        ]);
        $inbound = XrayInbound::query()->create(['server_id' => $server->id, 'external_id' => 81, 'is_active' => true, 'is_public' => true]);
        $proxy = $this->createProxyFixture($server, $inbound, 'selected-proxy.example.test', 8443);
        $this->createProxyFixture($server, $inbound, 'unselected-proxy.example.test', 9443);
        $shared = $this->createVlessFixture($service, $inbound, 'dedicated-free-key');
        $probe = $this->createVlessFixture($service, $inbound, 'probe-key');
        $inbound->healthCheck()->create(['probe_client_id' => $probe->uuid, 'probe_client_email' => $probe->name]);
        $this->createVlessFixture($ordinary, $inbound, 'ordinary-user-key');
        $external = $this->createSource('Unused external', true);
        $profile = $this->createCustomConfig($external, true);
        $profile->update(['is_free' => true, 'external_subscription_ids' => []]);
        $profile->outboundGroups()->create([
            'name' => 'Only selected proxy', 'tag' => 'free-proxy', 'proxy_ids' => [$proxy->id],
            'is_active' => true, 'strategy' => 'leastPing',
        ]);

        $profile->outboundGroups()->create([
            'name' => 'Configured selection', 'tag' => 'configured-proxy', 'proxy_ids' => [$proxy->id],
            'is_active' => true, 'strategy' => 'leastLoad', 'strategy_settings' => ['expected' => 2],
        ]);

        $payload = $this->typePayload([[
            'source_type' => 'xray_custom_config', 'source_id' => $profile->id, 'sort_order' => 0,
            'is_enabled' => true, 'is_free' => true,
        ]]);
        $payload['kind'] = SubscriptionType::KIND_CONNECT_FREE;

        $this->actingAs($this->createUser(isAdmin: true));
        $this->postJson(route('subscription-types.store'), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors(['items.0.source_id' => 'В профиле выбраны прокси-узлы.']);
        foreach ([$ordinary, $health] as $untrusted) {
            $this->postJson(route('subscription-types.store'), [...$payload, 'free_source_user_id' => $untrusted->id])
                ->assertUnprocessable()->assertJsonValidationErrors('free_source_user_id');
        }

        $payload['free_source_user_id'] = $service->id;
        $this->postJson(route('subscription-types.preview-draft'), $payload)->assertOk()->assertJsonCount(1, 'profiles');
        $this->post(route('subscription-types.store'), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('subscription_types', ['slug' => $payload['slug'], 'free_source_user_id' => $service->id]);
        $this->assertDatabaseHas('xray_custom_config_user', ['xray_custom_config_id' => $profile->id, 'user_id' => $service->id]);

        $this->mock(VlessConfigCrudService::class)->shouldNotReceive('disable');
        $this->artisan('configs:disable-overdue-debtors', ['user_id' => $service->id])->assertSuccessful();
        $this->assertTrue($shared->refresh()->enable);

        $link = route('subscription-types.show', $payload['slug']);
        $this->app['auth']->forgetGuards();
        $response = $this->getJson($link)->assertOk()->assertJsonCount(1)
            ->assertSee('selected-proxy.example.test')->assertDontSee('unselected-proxy.example.test')->assertDontSee('192.0.2.1')
            ->assertSee($shared->uuid)->assertDontSee($probe->uuid)->assertDontSee('ordinary-user-key')
            ->assertDontSee($health->uuid)->assertHeaderMissing('subscription-userinfo');

        $profile = json_decode($response->getContent(), associative: false, flags: JSON_THROW_ON_ERROR)[0];
        $strategies = array_column($profile->routing->balancers, 'strategy', 'tag');
        $this->assertSame('leastPing', $strategies['free-proxy']->type);
        $this->assertInstanceOf(\stdClass::class, $strategies['free-proxy']->settings);
        $this->assertSame([], get_object_vars($strategies['free-proxy']->settings));
        $this->assertSame('leastLoad', $strategies['configured-proxy']->type);
        $this->assertSame(2, $strategies['configured-proxy']->settings->expected);
        $this->assertSame(['free-proxy-'], array_column($profile->routing->balancers, 'selector', 'tag')['free-proxy']);

        // A missing pivot still leaves the dedicated runtime binding explicitly set by the Free type.
        $profileRecord = XrayCustomConfig::query()->whereKey($payload['items'][0]['source_id'])->firstOrFail();
        $profileRecord->userAssignments()->where('user_id', $service->id)->delete();
        $this->getJson($link)->assertOk()->assertJsonCount(1)->assertSee('selected-proxy.example.test');
        $this->assertDatabaseMissing('xray_custom_config_user', ['xray_custom_config_id' => $profileRecord->id, 'user_id' => $service->id]);

        $this->actingAs($this->createUser(isAdmin: true));
        $profileRecord->userAssignments()->create(['user_id' => $ordinary->id]);
        $edit = [
            'name' => $profileRecord->name, 'slug' => $profileRecord->slug, 'is_active' => true,
            'is_free' => true, 'is_public' => true, 'sort_order' => 0, 'user_ids' => [],
            'xray_inbound_ids' => [], 'external_subscription_config_ids' => [], 'external_subscription_ids' => [],
            'site_routing_ids' => [], 'proxy_ids' => [$proxy->id], 'base_settings_json' => '{}',
            'outbound_groups_json' => json_encode([[
                'name' => 'Renamed group', 'tag' => 'social-vpn', 'proxy_ids' => [$proxy->id],
                'is_active' => true, 'strategy' => 'leastPing',
            ]], JSON_THROW_ON_ERROR),
        ];
        $editRoute = route('xray-custom-configs.update', $profileRecord);
        $this->put($editRoute, $edit)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('xray_custom_config_user', ['xray_custom_config_id' => $profileRecord->id, 'user_id' => $service->id]);
        $this->assertDatabaseMissing('xray_custom_config_user', ['xray_custom_config_id' => $profileRecord->id, 'user_id' => $ordinary->id]);
        $this->getJson($link)->assertOk()->assertJsonPath('0.routing.balancers.0.tag', 'social-vpn');

        $type = SubscriptionType::query()->where('slug', $payload['slug'])->firstOrFail();
        $type->items()->update(['is_enabled' => false]);
        $this->put($editRoute, [...$edit, 'user_ids' => [$ordinary->id]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('xray_custom_config_user', ['xray_custom_config_id' => $profileRecord->id, 'user_id' => $service->id]);
        $this->assertDatabaseHas('xray_custom_config_user', ['xray_custom_config_id' => $profileRecord->id, 'user_id' => $ordinary->id]);
        $this->getJson($link)->assertOk()->assertExactJson([]);

        $type->items()->update(['is_enabled' => true]);
        $service->forceFill(['uuid' => fake()->uuid()])->save();
        $this->getJson($link)->assertOk()->assertExactJson([]);
    }

    public function test_admin_creates_a_dedicated_free_source_account_without_personal_access(): void
    {
        $this->actingAs($this->createUser(isAdmin: true));
        $payload = ['name' => 'Free source fixture', 'join_at' => '2026-01-01', 'is_free_source_user' => true];
        $this->postJson(route('users.store'), [...$payload, 'telegram' => '@ordinary'])
            ->assertUnprocessable()->assertJsonValidationErrors('telegram');
        $this->post(route('users.store'), $payload)->assertRedirect()->assertSessionHasNoErrors();

        $account = User::query()->freeSourceAccounts()->where('name', $payload['name'])->firstOrFail();
        $this->assertNull($account->uuid);
        $this->assertNull($account->telegram_id);
        $this->putJson(route('users.update', $account), [...$payload, 'is_active' => true, 'telegram' => '@ordinary'])
            ->assertUnprocessable()->assertJsonValidationErrors('telegram');
    }

    private function createProxyFixture(Server $server, XrayInbound $inbound, string $host, int $port): Proxy
    {
        $proxy = Proxy::query()->create([
            'name' => $host, 'server_id' => $server->id, 'xray_inbound_id' => $inbound->id, 'is_ready' => true,
        ]);
        $proxy->hosts()->create(['host' => $host, 'port' => $port, 'sort' => 0, 'is_active' => true]);

        return $proxy;
    }

    private function createVlessFixture(User $user, XrayInbound $inbound, string $key): VlessConfig
    {
        return VlessConfig::query()->create([
            'user_id' => $user->id, 'server_id' => $inbound->server_id, 'xray_inbound_id' => $inbound->id,
            'name' => $key, 'uuid' => fake()->uuid(), 'port' => 443, 'is_active' => true, 'enable' => true,
            'protocol' => 'vless', 'type' => 'tcp', 'encryption' => 'none', 'security' => 'none',
        ]);
    }

    private function createUser(bool $isAdmin = false): User
    {
        return User::query()->create([
            'name' => $isAdmin ? 'Admin' : 'Inactive user',
            'uuid' => fake()->uuid(),
            'is_admin' => $isAdmin,
        ]);
    }

    private function createSource(string $name, bool $isFree): VlessExternalSubscription
    {
        $uri = 'vless://'.fake()->uuid().'@external.example.com:443?type=tcp#External';
        $source = VlessExternalSubscription::query()->create([
            'name' => $name,
            'subtitle' => 'About '.$name,
            'connect_name_prefix' => $name,
            'type' => VlessExternalSubscription::TYPE_DIRECT,
            'source_url' => $uri,
            'is_free' => $isFree,
            'is_active' => true,
            'is_ready' => true,
        ]);
        $source->configs()->create([
            'config_key' => fake()->uuid(),
            'name' => $name,
            'normalized_name' => strtolower($name),
            'protocol' => 'vless',
            'url' => $uri,
            'sort_order' => 0,
        ]);

        return $source;
    }

    private function createCustomConfig(VlessExternalSubscription $source, bool $isPublic): XrayCustomConfig
    {
        return XrayCustomConfig::query()->create([
            'name' => 'Custom profile',
            'slug' => $isPublic ? 'public-profile' : 'private-profile',
            'subtitle' => 'Custom subtitle',
            'external_subscription_ids' => [$source->id],
            'is_active' => true,
            'is_public' => $isPublic,
            'is_free' => false,
        ]);
    }

    private function sourceItem(VlessExternalSubscription $source, int $order, bool $isFree = false): array
    {
        return ['source_type' => 'external_subscription', 'source_id' => $source->id, 'sort_order' => $order, 'is_free' => $isFree];
    }

    private function typePayload(array $items): array
    {
        return [
            'name' => 'Example subscription',
            'slug' => 'example-subscription',
            'kind' => 'connect',
            'format' => 'json',
            'is_active' => true,
            'requires_user_token' => false,
            'show_expired_placeholder' => false,
            'items' => $items,
        ];
    }
}
