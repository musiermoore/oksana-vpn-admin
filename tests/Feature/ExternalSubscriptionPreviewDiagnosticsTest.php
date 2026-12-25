<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\VlessExternalSubscription;
use App\Services\ExternalSubscriptions\ExternalSubscriptionNotModified;
use App\Services\ExternalSubscriptions\VlessExternalSubscriptionSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class ExternalSubscriptionPreviewDiagnosticsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://feed.example.test/list';

    private function payload(array $overrides = []): array
    {
        return array_replace([
            'name' => 'Preview fixture',
            'type' => 'subscription',
            'source_format' => 'direct',
            'source_url' => self::URL,
            'filter_pattern' => 'Germany',
            'geodata_source' => 'source',
            'include_in_main_subscription' => false,
            'include_in_whitelist' => false,
            'include_in_connect_v2' => false,
            'is_free' => false,
            'is_active' => true,
            'is_ready' => true,
        ], $overrides);
    }

    public function test_preview_explains_each_skipped_entry_before_name_filtering(): void
    {
        Http::preventStrayRequests();
        Http::fake([self::URL.'?hwid=*' => Http::response(base64_encode(implode("\n", [
            'vless://uuid@de.example.test:443?type=tcp#Germany',
            'vmess://sensitive-fixture#Unsupported',
            'vless://',
            'trojan://uuid@fr.example.test:443#France',
            '',
            'bad-sensitive-fixture',
        ])))]);
        $response = $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->postJson(route('vless-external-subscriptions.preview'), $this->payload())
            ->assertOk()->assertJsonCount(2, 'full')->assertJsonCount(1, 'filtered')
            ->assertJsonPath('source.http_status', 200)->assertJsonPath('source.format', 'base64_uri')
            ->assertJsonPath('source.candidates', 5)->assertJsonCount(3, 'skipped')
            ->assertJsonPath('skipped.0.position', 2)->assertJsonPath('skipped.0.name', 'Unsupported')
            ->assertJsonPath('skipped.0.protocol', 'vmess')->assertJsonPath('skipped.0.reason', 'unsupported_protocol')
            ->assertJsonPath('skipped.1.position', 3)->assertJsonPath('skipped.1.reason', 'invalid_uri')
            ->assertJsonPath('skipped.2.position', 5)->assertJsonPath('skipped.2.reason', 'invalid_uri');
        $this->assertStringNotContainsString('sensitive-fixture', json_encode($response->json('skipped'), JSON_THROW_ON_ERROR));
    }

    public function test_preview_identifies_unsupported_only_base64_and_unconvertible_json(): void
    {
        Http::preventStrayRequests();
        Http::fake([self::URL.'?hwid=*' => Http::sequence()
            ->push(base64_encode('wireguard://fixture#WG'))
            ->push([['remarks' => 'Unsupported JSON', 'outbounds' => [['protocol' => 'vmess', 'settings' => ['secret' => 'sensitive-fixture']]]], null])]);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->postJson(route('vless-external-subscriptions.preview'), $this->payload())
            ->assertOk()->assertJsonCount(0, 'full')->assertJsonPath('source.format', 'base64_uri')
            ->assertJsonPath('source.candidates', 1)->assertJsonPath('skipped.0.protocol', 'wireguard');
        $this->postJson(route('vless-external-subscriptions.preview'), $this->payload())
            ->assertOk()->assertJsonCount(0, 'full')->assertJsonPath('source.format', 'json')
            ->assertJsonPath('source.candidates', 2)->assertJsonPath('skipped.0.name', 'Unsupported JSON')
            ->assertJsonPath('skipped.0.reason', 'invalid_json_profile')->assertJsonPath('skipped.0.protocol', 'vmess')->assertJsonCount(2, 'skipped')
            ->assertDontSee('sensitive-fixture');
    }

    public function test_not_modified_does_not_clear_saved_configs_or_show_an_empty_preview(): void
    {
        Http::preventStrayRequests();
        Http::fake([self::URL.'?hwid=*' => Http::sequence()
            ->push('vless://uuid@de.example.test:443#Germany')->push('', 304)->push('', 304)->push('', 200)]);
        $subscription = VlessExternalSubscription::query()->create($this->payload());
        $service = app(VlessExternalSubscriptionSyncService::class);
        $service->sync($subscription);
        $this->assertCount(1, $subscription->configs()->get());
        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->postJson(route('vless-external-subscriptions.preview'), $this->payload())
            ->assertUnprocessable()->assertJsonPath('message', (new ExternalSubscriptionNotModified)->getMessage());
        try {
            $service->sync($subscription);
            $this->fail('A 304 must not be treated as an empty successful sync.');
        } catch (ExternalSubscriptionNotModified) {
            $this->assertCount(1, $subscription->configs()->get());
        }
        $this->postJson(route('vless-external-subscriptions.preview'), $this->payload())
            ->assertOk()->assertJsonPath('source.http_status', 200)->assertJsonPath('source.candidates', 0)
            ->assertJsonCount(0, 'full')->assertJsonCount(0, 'skipped');
    }
}
