<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Server;
use App\Models\User;
use App\Models\XrayCustomConfig;
use App\Models\XrayCustomConfigOutboundGroup;
use App\Models\XrayCustomConfigUser;
use App\Models\XrayInbound;
use App\Models\XrayRouting;
use App\Models\XrayRoutingDnsSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class XrayCustomConfigControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_form_includes_inbound_protocol_and_remark(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $server = Server::query()->create([
            'name' => 'Germany',
            'code' => 'DE-1',
            'sort_order' => 1,
            'ip' => '10.0.0.10',
            'type' => Server::TYPE_VLESS,
        ]);
        $inbound = XrayInbound::query()->create([
            'server_id' => $server->id,
            'external_id' => 1,
            'sort_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'params' => ['protocol' => 'vless', 'remark' => 'Main VLESS'],
        ]);

        $this->actingAs($admin)
            ->get(route('xray-custom-configs.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('XrayCustomConfigs/Form')
                ->where('targets.servers.0.xray_inbounds.0.id', $inbound->id)
                ->where('targets.servers.0.xray_inbounds.0.protocol', 'vless')
                ->where('targets.servers.0.xray_inbounds.0.remark', 'Main VLESS')
            );
    }

    public function test_edit_form_can_disable_a_custom_config(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $config = XrayCustomConfig::query()->create([
            'name' => 'Custom config',
            'slug' => 'custom-config',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->actingAs($admin)
            ->put(route('xray-custom-configs.update', $config), [
                'name' => $config->name,
                'slug' => $config->slug,
                'description' => null,
                'xray_inbound_ids' => [],
                'external_subscription_config_ids' => [],
                'external_subscription_ids' => [],
                'proxy_ids' => [],
                'site_routing_ids' => [],
                'base_settings_json' => '{}',
                'outbound_groups_json' => '[]',
                'is_active' => false,
                'sort_order' => 1,
            ])
            ->assertRedirect();

        $this->assertFalse($config->fresh()->is_active);
    }

    public function test_edit_discards_proxy_ids_that_no_longer_exist(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $config = XrayCustomConfig::query()->create([
            'name' => 'Custom config',
            'slug' => 'custom-config',
            'proxy_ids' => [999999],
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->actingAs($admin)
            ->put(route('xray-custom-configs.update', $config), [
                'name' => $config->name,
                'slug' => $config->slug,
                'description' => null,
                'xray_inbound_ids' => [],
                'external_subscription_config_ids' => [],
                'external_subscription_ids' => [],
                'proxy_ids' => [999999],
                'site_routing_ids' => [],
                'base_settings_json' => '{}',
                'outbound_groups_json' => '[]',
                'is_active' => true,
                'sort_order' => 1,
            ])
            ->assertRedirect();

        $this->assertSame([], $config->fresh()->proxy_ids);
    }

    public function test_edit_removes_group_members_that_are_not_selected_as_config_sources(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $server = Server::query()->create([
            'name' => 'Germany',
            'code' => 'DE-1',
            'sort_order' => 1,
            'ip' => '10.0.0.10',
            'type' => Server::TYPE_VLESS,
        ]);
        $inbound = XrayInbound::query()->create([
            'server_id' => $server->id,
            'external_id' => 1,
            'sort_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'params' => ['protocol' => 'vless'],
        ]);
        $config = XrayCustomConfig::query()->create([
            'name' => 'Custom config',
            'slug' => 'custom-config',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->actingAs($admin)
            ->put(route('xray-custom-configs.update', $config), [
                'name' => $config->name,
                'slug' => $config->slug,
                'description' => null,
                'xray_inbound_ids' => [$inbound->id],
                'external_subscription_config_ids' => [],
                'external_subscription_ids' => [],
                'proxy_ids' => [],
                'site_routing_ids' => [],
                'base_settings_json' => '{}',
                'outbound_groups_json' => json_encode([[
                    'name' => 'Germany pool',
                    'tag' => 'germany-pool',
                    'strategy' => 'roundRobin',
                    'xray_inbound_ids' => [$inbound->id, 999999],
                    'external_subscription_config_ids' => [],
                    'external_subscription_ids' => [],
                    'proxy_ids' => [],
                    'is_active' => true,
                ]], JSON_THROW_ON_ERROR),
                'is_active' => true,
                'sort_order' => 1,
            ])
            ->assertRedirect();

        $group = XrayCustomConfigOutboundGroup::query()
            ->where('xray_custom_config_id', $config->id)
            ->firstOrFail();

        $this->assertSame([$inbound->id], $group->xray_inbound_ids);
    }

    public function test_admin_can_duplicate_a_custom_config_without_copying_user_assignments(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $assignedUser = User::factory()->create();
        $config = XrayCustomConfig::query()->create([
            'name' => 'Custom config',
            'slug' => 'custom-config',
            'description' => 'Profile description',
            'xray_inbound_ids' => [10, 11],
            'base_settings' => ['log' => ['loglevel' => 'warning']],
            'is_active' => true,
            'is_public' => false,
            'sort_order' => 3,
        ]);
        $fallback = XrayCustomConfigOutboundGroup::query()->create([
            'xray_custom_config_id' => $config->id,
            'name' => 'Fallback',
            'tag' => 'fallback',
            'strategy' => 'random',
            'sort_order' => 0,
        ]);
        XrayCustomConfigOutboundGroup::query()->create([
            'xray_custom_config_id' => $config->id,
            'name' => 'Primary',
            'tag' => 'primary',
            'strategy' => 'roundRobin',
            'fallback_group_id' => $fallback->id,
            'sort_order' => 1,
        ]);
        $routing = XrayRouting::query()->create([
            'name' => 'Route',
            'rules' => [['domain' => ['example.com'], 'balancerTag' => 'primary']],
        ]);
        $config->siteRoutings()->attach($routing, ['sort_order' => 0]);
        XrayCustomConfigUser::query()->create([
            'xray_custom_config_id' => $config->id,
            'user_id' => $assignedUser->id,
        ]);
        XrayCustomConfig::query()->create([
            'name' => 'Existing copy',
            'slug' => 'custom-config-copy',
            'is_active' => false,
            'sort_order' => 4,
        ]);

        $response = $this->actingAs($admin)
            ->post(route('xray-custom-configs.duplicate', $config));

        $copy = XrayCustomConfig::query()->where('slug', 'custom-config-copy-2')->firstOrFail();
        $response->assertRedirect(route('xray-custom-configs.edit', $copy));
        $this->assertSame('Custom config (копия)', $copy->name);
        $this->assertSame('Profile description', $copy->description);
        $this->assertSame([10, 11], $copy->xray_inbound_ids);
        $this->assertSame(['log' => ['loglevel' => 'warning']], $copy->base_settings);
        $this->assertFalse($copy->is_active);
        $this->assertFalse($copy->is_public);
        $this->assertSame(5, $copy->sort_order);
        $this->assertDatabaseHas('xray_custom_config_outbound_groups', [
            'xray_custom_config_id' => $copy->id,
            'tag' => 'primary',
        ]);
        $copiedPrimary = $copy->outboundGroups()->where('tag', 'primary')->firstOrFail();
        $this->assertSame(
            $copy->outboundGroups()->where('tag', 'fallback')->value('id'),
            $copiedPrimary->fallback_group_id,
        );
        $this->assertSame([$routing->id], $copy->siteRoutings->modelKeys());
        $this->assertSame(0, XrayCustomConfigUser::query()->where('xray_custom_config_id', $copy->id)->count());
    }

    public function test_shared_site_routing_updates_every_attached_config_and_previews_draft_order(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'is_active' => true]);
        $this->actingAs($admin);
        $domains = ['domain:ozon.ru', 'domain:wb.ru', 'geosite:category-a', 'geosite:category-b'];
        $rules = [
            ['type' => 'field', 'domain' => $domains, 'outboundTag' => 'direct'],
            ['type' => 'field', 'domain' => ['geosite:ads'], 'outboundTag' => 'block'],
            ['type' => 'field', 'network' => 'tcp,udp', 'outboundTag' => 'proxy'],
        ];
        $unsortedRules = $rules;
        $unsortedRules[0]['domain'] = ['geosite:category-b', 'domain:wb.ru', 'geosite:category-a', 'domain:ozon.ru'];
        $routePayload = [
            'name' => 'Shared sites',
            'is_active' => true,
            'routing_json' => json_encode(['rules' => $unsortedRules], JSON_THROW_ON_ERROR),
        ];
        $resource = $this->postJson(route('xray-site-routings.store'), $routePayload)
            ->assertCreated()->assertJsonPath('resource.routing.rules', $rules)
            ->json('resource');
        $shared = XrayRouting::query()->findOrFail($resource['id']);
        $this->assertSame($domains, $shared->rules[0]['domain']);
        $shared->update(['rules' => $unsortedRules]);
        $managed = XrayRouting::query()->create([
            'name' => 'Managed rule',
            'outbound' => 'direct',
            'rules' => ['domain' => ['domain:managed.test']],
            'is_active' => true,
        ]);
        $editUrl = route('xray-routings.edit', $resource['id']);
        $this->get(route('xray-routings.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('XrayRoutings/Index')
                ->has('routings.data', 2)
                ->where('routings.data.0.id', $resource['id'])
                ->where('routings.data.0.outbound', null)
                ->where('routings.data.0.rules', $rules)
                ->where('routings.data.0.links.edit', $editUrl)
                ->where('routings.data.0.links.update', $resource['update_url'])
                ->where('routings.data.1.id', $managed->id)
            );
        $editPage = $this->get($editUrl)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('XrayRoutings/Edit')
                ->where('site_routing.id', $resource['id'])
                ->where('site_routing.routing.rules', $rules)
                ->where('site_routing.update_url', $resource['update_url'])
                ->has('linked_configs', 0)
            );
        $configPayload = [
            'name' => 'Custom config',
            'slug' => 'first',
            'xray_inbound_ids' => [],
            'external_subscription_config_ids' => [],
            'external_subscription_ids' => [],
            'proxy_ids' => [],
            'site_routing_ids' => [$managed->id, $resource['id']],
            'base_settings_json' => '{}',
            'outbound_groups_json' => '[{"name":"Main","tag":"main","strategy":"roundRobin"}]',
            'is_active' => true,
            'sort_order' => 1,
        ];

        foreach (['first', 'second'] as $slug) {
            $this->post(route('xray-custom-configs.store'), [...$configPayload, 'slug' => $slug])
                ->assertSessionHasNoErrors()->assertRedirect();
        }
        $first = XrayCustomConfig::query()->where('slug', 'first')->firstOrFail();
        $second = XrayCustomConfig::query()->where('slug', 'second')->firstOrFail();

        $this->get(route('xray-custom-configs.edit', $first))
            ->assertInertia(fn (Assert $page) => $page
                ->where('config.site_routing_ids', [$managed->id, $resource['id']])
                ->has('site_routings', 2)
                ->where('site_routings.0.id', $resource['id'])
                ->missing('targets.routings')
            );
        $this->postJson(route('xray-custom-configs.preview-edit-draft', $first), [
            ...$configPayload,
            'site_routing_ids' => [$resource['id']],
        ])->assertOk()
            ->assertJsonCount(3, 'content.0.routing.rules')
            ->assertJsonPath('content.0.routing.rules.0.domain', $domains)
            ->assertJsonPath('content.0.routing.rules.2.balancerTag', 'main');
        $this->assertSame([$managed->id, $resource['id']], $first->siteRoutings->modelKeys());

        $rules[0]['domain'] = ['geosite:category-b', 'domain:changed.test'];
        $this->putJson($editPage->inertiaProps('site_routing.update_url'), [
            ...$routePayload,
            'routing_json' => json_encode(['rules' => $rules], JSON_THROW_ON_ERROR),
        ])->assertOk()->assertJsonPath('resource.routing.rules.0.domain', ['domain:changed.test', 'geosite:category-b']);
        $this->assertSame(['domain:changed.test', 'geosite:category-b'], $shared->fresh()->rules[0]['domain']);
        foreach ([$first, $second] as $config) {
            $this->postJson(route('xray-custom-configs.preview', $config))
                ->assertOk()
                ->assertJsonCount(4, 'content.0.routing.rules')
                ->assertJsonPath('content.0.routing.rules.0.domain', ['domain:managed.test'])
                ->assertJsonPath('content.0.routing.rules.1.domain', ['domain:changed.test', 'geosite:category-b'])
                ->assertJsonPath('content.0.routing.rules.2.outboundTag', 'block')
                ->assertJsonPath('content.0.routing.rules.3.network', 'tcp,udp')
                ->assertJsonPath('content.0.routing.rules.3.balancerTag', 'main');
        }

        $replacement = XrayRouting::query()->create([
            'name' => 'Replacement route',
            'rules' => [['type' => 'field', 'domain' => ['domain:replacement.test'], 'outboundTag' => 'direct']],
        ]);
        $replacementIds = [$managed->id, $replacement->id];
        $this->put(route('xray-custom-configs.update', $first), [...$configPayload, 'site_routing_ids' => $replacementIds])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($replacementIds, $first->fresh()->siteRoutings->modelKeys());
        $this->postJson(route('xray-custom-configs.preview', $first))
            ->assertOk()
            ->assertJsonPath('content.0.routing.rules.0.domain', ['domain:managed.test'])
            ->assertJsonPath('content.0.routing.rules.1.domain', ['domain:replacement.test']);

        $this->put(route('xray-custom-configs.update', $first), [...$configPayload, 'site_routing_ids' => []])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame([], $first->fresh()->siteRoutings->modelKeys());
        $this->assertSame([$managed->id, $resource['id']], $second->siteRoutings->modelKeys());
    }

    public function test_routing_edit_lists_linked_custom_configs_and_their_status(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $siteRoute = XrayRouting::query()->create([
            'name' => 'Shared sites',
            'rules' => [['type' => 'field', 'domain' => ['domain:example.org'], 'outboundTag' => 'direct']],
        ]);
        $subscriptionRule = XrayRouting::query()->create([
            'name' => 'Subscription rule',
            'outbound' => 'direct',
            'rules' => ['domain' => ['domain:example.org']],
        ]);
        $disabled = XrayCustomConfig::query()->create([
            'name' => 'Beta',
            'slug' => 'beta',
            'is_active' => false,
        ]);
        $active = XrayCustomConfig::query()->create([
            'name' => 'Alpha',
            'slug' => 'alpha',
            'is_active' => true,
        ]);
        $disabled->siteRoutings()->attach($siteRoute, ['sort_order' => 0]);
        $active->siteRoutings()->attach([
            $siteRoute->id => ['sort_order' => 0],
            $subscriptionRule->id => ['sort_order' => 1],
        ]);

        $activeConfig = [
            'id' => $active->id,
            'name' => 'Alpha',
            'is_active' => true,
            'edit_url' => route('xray-custom-configs.edit', $active),
        ];
        $disabledConfig = [
            'id' => $disabled->id,
            'name' => 'Beta',
            'is_active' => false,
            'edit_url' => route('xray-custom-configs.edit', $disabled),
        ];

        $this->actingAs($admin)
            ->get(route('xray-routings.edit', $siteRoute))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('linked_configs', [$activeConfig, $disabledConfig]));
        $this->get(route('xray-routings.edit', $subscriptionRule))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('linked_configs', [$activeConfig]));

        $active->siteRoutings()->detach($siteRoute);
        $this->get(route('xray-routings.edit', $siteRoute))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('linked_configs', [$disabledConfig]));
    }

    public function test_site_routing_requires_an_object_with_one_target_per_rule(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->postJson(route('xray-site-routings.store'), [
                'name' => 'Invalid route',
                'is_active' => true,
                'routing_json' => '{"rules":[{"network":"tcp","outboundTag":"direct","balancerTag":"main"}]}',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('routing_json');
    }

    public function test_admin_can_create_a_custom_dns_resource_with_structured_servers(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $servers = [
            [
                'address' => '8.8.8.8',
                'domains' => ['domain:openai.com'],
                'skipFallback' => true,
            ],
            '8.8.8.8',
        ];

        $this->actingAs($admin)
            ->postJson(route('xray-dns-settings.store'), [
                'name' => 'Structured DNS',
                'description' => 'DNS for a custom JSON config.',
                'servers' => $servers,
                'query_strategy' => 'UseIPv4',
                'is_default' => false,
            ])
            ->assertOk();

        $this->assertSame($servers, XrayRoutingDnsSettings::query()->firstOrFail()->servers);
    }

    public function test_admin_can_update_an_existing_custom_dns_resource(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $settings = XrayRoutingDnsSettings::query()->create([
            'name' => 'Old DNS',
            'servers' => ['1.1.1.1'],
            'query_strategy' => 'UseIPv4',
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->putJson(route('xray-dns-settings.update', $settings), [
                'name' => 'Updated DNS',
                'description' => 'Updated DNS resource.',
                'servers' => [
                    ['address' => '8.8.8.8', 'skipFallback' => false],
                ],
                'query_strategy' => 'UseIPv4',
                'is_default' => true,
            ])
            ->assertOk();

        $settings->refresh();
        $this->assertSame('Updated DNS', $settings->name);
        $this->assertSame([['address' => '8.8.8.8', 'skipFallback' => false]], $settings->servers);
        $this->assertTrue($settings->is_default);
    }

    public function test_custom_config_form_includes_the_dns_update_url(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $settings = XrayRoutingDnsSettings::query()->create([
            'name' => 'Editable DNS',
            'servers' => ['8.8.8.8'],
            'query_strategy' => 'UseIPv4',
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('xray-custom-configs.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('dns_settings.0.id', $settings->id)
                ->where('dns_settings.0.update_url', route('xray-dns-settings.update', $settings))
            );
    }
}
