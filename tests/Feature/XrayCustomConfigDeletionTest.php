<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ConfigGroup;
use App\Models\Proxy;
use App\Models\Server;
use App\Models\SubscriptionType;
use App\Models\SubscriptionTypeItem;
use App\Models\User;
use App\Models\VlessExternalSubscription;
use App\Models\XrayCustomConfig;
use App\Models\XrayInbound;
use App\Models\XrayRouting;
use App\Models\XrayRoutingDnsSettings;
use App\Models\XrayRoutingGeodata;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class XrayCustomConfigDeletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_deletes_only_unused_profile_and_its_own_links(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $profile = $this->profile();
        $server = Server::query()->create([
            'name' => 'Fixture server', 'code' => 'FIX', 'ip' => '192.0.2.1', 'type' => Server::TYPE_VLESS,
        ]);
        $inbound = XrayInbound::query()->create([
            'server_id' => $server->id, 'external_id' => 42, 'is_active' => true,
            'params' => ['protocol' => 'vless', 'remark' => 'Fixture inbound'],
        ]);
        $proxy = new Proxy([
            'name' => 'Fixture proxy', 'server_id' => $server->id,
            'xray_inbound_id' => $inbound->id, 'is_ready' => true,
        ]);
        $proxy->forceFill(['id' => $profile->id])->save();
        $source = VlessExternalSubscription::query()->create([
            'name' => 'Fixture feed', 'connect_name_prefix' => 'Fixture', 'type' => 'direct',
            'source_url' => 'vless://test@example.test:443?type=tcp', 'is_active' => true,
        ]);
        $dns = XrayRoutingDnsSettings::query()->create(['name' => 'Shared DNS', 'servers' => ['1.1.1.1']]);
        $geodata = XrayRoutingGeodata::query()->create(['name' => 'Shared geodata']);
        $group = ConfigGroup::query()->create(['name' => 'Shared client group']);
        $routing = XrayRouting::query()->create([
            'name' => 'Shared rule', 'outbound' => null, 'is_active' => true,
            'rules' => [['type' => 'field', 'outboundTag' => 'direct', 'domain' => ['domain:fixture.test']]],
        ]);
        $profile->update([
            'xray_inbound_ids' => [$inbound->id], 'proxy_ids' => [$proxy->id],
            'external_subscription_ids' => [$source->id], 'dns_settings_id' => $dns->id,
            'geodata_id' => $geodata->id,
        ]);
        $other = $this->profile();
        $other->configGroups()->attach($group);
        $other->siteRoutings()->attach($routing, ['mode' => 'explicit', 'sort_order' => 0]);

        $profile->configGroups()->attach($group);
        $profile->siteRoutings()->attach($routing, ['mode' => 'explicit', 'sort_order' => 0]);
        $mapping = $profile->clientGeodata()->create(['client_key' => 'happ', 'geodata_id' => $geodata->id]);
        $outbound = $profile->outboundGroups()->create(['name' => 'Own outbound', 'tag' => 'own', 'strategy' => 'roundRobin']);
        // Source IDs are namespaced: an equal proxy ID in a subscription must not protect the unrelated profile.
        $proxyItem = $this->subscription()->items()->create([
            'source_type' => SubscriptionTypeItem::SOURCE_PROXY, 'source_id' => $proxy->id,
        ]);

        $this->actingAs($admin)->delete(route('xray-custom-configs.destroy', $profile))
            ->assertRedirect(route('xray-custom-configs.index'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Конфигурация удалена.');

        $this->assertModelMissing($profile);
        $this->assertModelMissing($mapping);
        $this->assertModelMissing($outbound);
        $this->assertDatabaseMissing('config_group_items', [
            'groupable_type' => $profile->getMorphClass(), 'groupable_id' => $profile->id,
        ]);
        $this->assertDatabaseMissing('xray_custom_config_routing', ['xray_custom_config_id' => $profile->id]);
        foreach ([$server, $inbound, $proxy, $source, $dns, $geodata, $group, $routing, $other, $proxyItem] as $shared) {
            $this->assertModelExists($shared);
        }
        $this->assertTrue($other->configGroups()->whereKey($group->id)->exists());
        $this->assertTrue($other->siteRoutings()->whereKey($routing->id)->exists());
    }

    public function test_subscription_reference_even_when_disabled_prevents_deletion(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $profile = $this->profile();
        $subscription = $this->subscription();
        $reference = $subscription->items()->create([
            'source_type' => SubscriptionTypeItem::SOURCE_XRAY_CUSTOM_CONFIG,
            'source_id' => $profile->id, 'is_enabled' => true,
        ]);

        $this->actingAs($admin)->deleteJson(route('xray-custom-configs.destroy', $profile))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('configuration');
        $reference->update(['is_enabled' => false]);
        $subscription->update(['is_active' => false]);
        $this->deleteJson(route('xray-custom-configs.destroy', $profile))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('configuration');
        $this->assertModelExists($reference);
        $this->assertModelExists($profile);

        $reference->delete();
        $this->delete(route('xray-custom-configs.destroy', $profile))
            ->assertRedirect(route('xray-custom-configs.index'));
        $this->assertModelMissing($profile);
        $this->assertModelExists($subscription);
    }

    public function test_user_assignment_and_price_history_prevent_deletion(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $user = User::factory()->create();
        $profile = $this->profile();
        $assignment = $profile->userAssignments()->create(['user_id' => $user->id]);
        $price = $assignment->prices()->create(['price' => 400, 'effective_from' => now()]);

        $this->actingAs($admin)->deleteJson(route('xray-custom-configs.destroy', $profile))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('configuration');

        $this->assertModelExists($profile);
        $this->assertModelExists($assignment);
        $this->assertModelExists($price);
    }

    public function test_legacy_profile_must_be_disabled_before_deletion(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $profile = $this->profile(['include_in_legacy' => true, 'is_active' => true]);
        $this->actingAs($admin)->deleteJson(route('xray-custom-configs.destroy', $profile))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('configuration');
        $this->assertModelExists($profile);

        $profile->update(['is_active' => false]);
        $this->delete(route('xray-custom-configs.destroy', $profile))
            ->assertRedirect(route('xray-custom-configs.index'));
        $this->assertModelMissing($profile);
        $this->deleteJson(route('xray-custom-configs.destroy', $profile))->assertNotFound();
    }

    public function test_only_admin_can_delete_profile(): void
    {
        $profile = $this->profile();
        $this->deleteJson(route('xray-custom-configs.destroy', $profile))->assertUnauthorized();
        $this->actingAs(User::factory()->create(['is_admin' => false]))
            ->deleteJson(route('xray-custom-configs.destroy', $profile))->assertForbidden();
        $this->assertModelExists($profile);
    }

    private function profile(array $overrides = []): XrayCustomConfig
    {
        return XrayCustomConfig::query()->create([
            'name' => 'Fixture profile', 'slug' => fake()->uuid(), 'configuration_type' => 'custom',
            'output_format' => 'json', 'include_in_legacy' => false, 'is_active' => true,
            ...$overrides,
        ]);
    }

    private function subscription(): SubscriptionType
    {
        return SubscriptionType::query()->create([
            'name' => 'Fixture subscription', 'slug' => fake()->uuid(), 'kind' => 'connect_v2',
            'format' => 'json', 'is_active' => true,
        ]);
    }
}
