<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\SubscriptionType;
use App\Models\User;
use App\Models\UserConnectedDevice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class SubscriptionResponseHeadersAndDevicesTest extends TestCase
{
    use RefreshDatabase;

    private function type(string $slug, bool $requiresToken = true, ?array $headers = null): SubscriptionType
    {
        return SubscriptionType::query()->create([
            'name' => 'Example', 'slug' => $slug, 'kind' => 'connect', 'format' => 'json',
            'is_active' => true, 'requires_user_token' => $requiresToken, 'show_expired_placeholder' => false,
            'response_headers' => $headers,
        ]);
    }

    private function requestPayload(array $headers): array
    {
        return [
            'name' => 'Example', 'slug' => 'header-config-test', 'kind' => 'connect', 'format' => 'json',
            'is_active' => true, 'requires_user_token' => true, 'show_expired_placeholder' => false,
            'items' => [], 'response_headers' => $headers,
        ];
    }

    public function test_new_subscription_records_slug_and_version_and_upgrades_do_not_duplicate_history(): void
    {
        $user = User::factory()->create(['uuid' => (string) \Illuminate\Support\Str::uuid()]);
        $first = $this->type('client-main-test');
        $second = $this->type(str_repeat('a', 64));
        $url = route('subscription-types.show', ['subscriptionType' => $first->slug, 'token' => $user->uuid]);
        $this->withHeader('User-Agent', 'OksanaVPN-Desktop')->get($url)->assertOk();
        $this->withHeader('User-Agent', 'OksanaVPN-Client/0.2.3')->get($url)->assertOk();
        $this->withHeader('User-Agent', 'OksanaVPN-Client/0.2.4')->get($url)->assertOk();

        $this->assertDatabaseHas('user_connected_devices', [
            'user_id' => $user->id, 'connection_route' => 'sub.client-main-test',
            'user_agent' => 'OksanaVPN-Client/0.2.4', 'client_version' => '0.2.4',
            'device' => 'OksanaVPN-Client 0.2.4', 'connection_count' => 3,
            'user_agent_hash' => hash('sha256', 'OksanaVPN-Desktop'),
        ]);
        $this->assertSame(1, UserConnectedDevice::query()->where('user_id', $user->id)->count());
        $this->get(route('subscription-types.show', ['subscriptionType' => $second->slug, 'token' => $user->uuid]))->assertOk();
        $this->assertDatabaseHas('user_connected_devices', ['user_id' => $user->id, 'connection_route' => 'sub.'.$second->slug]);
        $this->assertSame(2, UserConnectedDevice::query()->where('user_id', $user->id)->count());

        $this->get($url.'&skip_connection=1')->assertOk();
        $this->assertDatabaseHas('user_connected_devices', ['user_id' => $user->id, 'connection_route' => 'sub.client-main-test', 'connection_count' => 3]);
    }

    public function test_static_headers_are_customizable_but_never_attribute_a_device_or_emit_usage(): void
    {
        $user = User::factory()->create(['uuid' => (string) \Illuminate\Support\Str::uuid()]);
        $type = $this->type('static-header-test', false, [
            ['name' => 'profile-title', 'value' => 'Бесплатная подписка'],
            ['name' => 'profile-update-interval', 'value' => '2'],
            ['name' => 'support-url', 'value' => 'https://t.me/example_bot'],
            ['name' => 'bot-url', 'value' => 'https://t.me/example_bot'],
            ['name' => 'profile-web-page-url', 'value' => 'https://example.com/'],
            ['name' => 'announce-url', 'value' => 'https://t.me/example_chat'],
            ['name' => 'x-profile-custom', 'value' => 'enabled'],
            // Even corrupted manually-written settings must never override protected values.
            ['name' => 'Subscription-Userinfo', 'value' => 'upload=123'],
            ['name' => 'Set-Cookie', 'value' => 'foo=bar'],
        ]);
        $this->withHeader('User-Agent', 'OksanaVPN-Client/0.2.3')
            ->get(route('subscription-types.show', ['subscriptionType' => $type->slug, 'token' => $user->uuid]))
            ->assertOk()
            ->assertHeader('profile-title', 'base64:'.base64_encode('Бесплатная подписка'))
            ->assertHeader('profile-update-interval', '2')
            ->assertHeader('support-url', 'https://t.me/example_bot')
            ->assertHeader('bot-url', 'https://t.me/example_bot')
            ->assertHeader('profile-web-page-url', 'https://example.com/')
            ->assertHeader('announce-url', 'https://t.me/example_chat')
            ->assertHeader('x-profile-custom', 'enabled')
            ->assertHeaderMissing('subscription-userinfo')
            ->assertHeaderMissing('x-subscription-devices-limit');

        $this->assertDatabaseMissing('user_connected_devices', ['user_id' => $user->id]);
    }

    public function test_saved_headers_use_legacy_defaults_and_allow_explicit_removal(): void
    {
        config([
            'services.telegram.incy_links.bot' => 'https://t.me/test_bot',
            'services.telegram.incy_links.chat' => 'https://t.me/test_chat',
            'services.vless.profile_web_page_url' => 'https://example.com/',
        ]);
        $user = User::factory()->create(['uuid' => (string) \Illuminate\Support\Str::uuid()]);
        $type = $this->type('header-config-test');
        $url = route('subscription-types.show', ['subscriptionType' => $type->slug, 'token' => $user->uuid]);
        $this->get($url)->assertOk()->assertHeader('support-url', 'https://t.me/test_bot')
            ->assertHeader('announce-url', 'https://t.me/test_chat')->assertHeader('profile-update-interval', '24')
            ->assertHeader('profile-title', 'Example')->assertHeader('subscription-userinfo');

        $headers = [['name' => 'Profile-Update-Interval', 'value' => '1'], ['name' => 'Support-Url', 'value' => 'https://example.com/help']];
        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->put(route('subscription-types.update', $type), $this->requestPayload($headers))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->get(route('subscription-types.edit', $type))->assertOk()->assertInertia(fn (Assert $page) =>
            $page->component('SubscriptionTypes/Edit')->has('type.response_headers', 2)
                ->where('type.response_headers.0.name', 'Profile-Update-Interval'));
        $this->get($url)->assertOk()->assertHeader('profile-update-interval', '1')
            ->assertHeader('support-url', 'https://example.com/help')->assertHeaderMissing('announce-url')
            ->assertHeader('subscription-userinfo');
        $this->put(route('subscription-types.update', $type), $this->requestPayload([]))->assertRedirect()->assertSessionHasNoErrors();
        $this->get($url)->assertOk()->assertHeaderMissing('support-url')->assertHeader('profile-update-interval', '24');
    }

    public function test_header_injection_reserved_headers_and_invalid_values_are_rejected(): void
    {
        $type = $this->type('header-config-test');
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        foreach ([
            ['name' => 'Set-Cookie', 'value' => 'bad'],
            ['name' => 'Content-Type', 'value' => 'text/html'],
            ['name' => 'Subscription-Userinfo', 'value' => 'upload=1'],
            ['name' => 'X-Subscription-Devices-Limit', 'value' => '999'],
            ['name' => 'x-accel-redirect', 'value' => '/secret'],
        ] as $header) {
            $this->put(route('subscription-types.update', $type), $this->requestPayload([$header]))
                ->assertSessionHasErrors('response_headers.0.name');
        }
        foreach ([
            ['name' => 'profile-title', 'value' => "bad\r\nSet-Cookie: x=1"],
            ['name' => 'profile-update-interval', 'value' => '1000'],
            ['name' => 'support-url', 'value' => 'javascript:alert(1)'],
        ] as $header) {
            $this->put(route('subscription-types.update', $type), $this->requestPayload([$header]))
                ->assertSessionHasErrors('response_headers.0.value');
        }
        $this->put(route('subscription-types.update', $type), $this->requestPayload([
            ['name' => 'Support-Url', 'value' => 'https://example.com/'],
            ['name' => 'support-url', 'value' => 'https://example.org/'],
        ]))->assertSessionHasErrors('response_headers.1.name');
    }
}
