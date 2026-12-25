<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ExternalSubscriptionSourceFormat;
use App\Models\VlessExternalSubscription;
use App\Services\ExternalSubscriptions\ExternalSubscriptionPullHeaders;
use App\Services\ExternalSubscriptions\Incy\IncyCryptLinkDecoder;
use App\Services\ExternalSubscriptions\Incy\IncyCryptLinkEncoder;
use App\Services\ExternalSubscriptions\VlessExternalSubscriptionSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class IncyExternalSubscriptionSyncServiceTest extends TestCase
{
    use RefreshDatabase;

    private const KEYMAT_URL = 'https://raw.githubusercontent.com/INCY-DEV/incy-link-encoder/main/src/keymat.ts';

    private const REMOTE_INCY_REDIRECT_URL = 'https://cdn.pecan.run/subs/339dccc0-7b60-4113-8dd2-b81ce1be2643/incy';

    private const INCY_LINK = 'incy://crypt1/cBPLdHf4fh1Whu-hrs_zaK5fh963i5REvIJBTbBuTU5z_qb_mJzAIhFUtdnd_ySLZ0O9GI-oi_uU67PFlGR3gT3OFWiAi0BjKnGQJYL3vTwSy13sLMf1PskI1WoHY0vpPjWsOSASFvfC2dc4UhxOj2neCRXiP25TdQKGNs_2so6wdxVed0E';

    private const DECODED_SUBSCRIPTION_URL = 'https://c.secu.lat/ssub/339dccc0-7b60-4113-8dd2-b81ce1be2643';

    private const HWID_QUERY = '?hwid=FDF6AEBA-F2D1-1427-A187-825EBAB56056';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();
    }

    public function test_sync_decodes_direct_incy_link_for_subscription_type(): void
    {
        Http::fake([
            self::KEYMAT_URL => Http::response($this->keymatSource()),
            self::DECODED_SUBSCRIPTION_URL.self::HWID_QUERY => Http::response(base64_encode(
                "vless://uuid-1@de.example.com:443?type=tcp&security=reality#Germany 1\n".
                "vless://uuid-2@fr.example.com:443?type=tcp&security=reality#France 2\n".
                "vless://uuid-3@es.example.com:443?type=tcp&security=reality#Spain 3\n"
            )),
        ]);

        $subscription = VlessExternalSubscription::query()->create([
            'name' => 'INCY WL',
            'type' => VlessExternalSubscription::TYPE_SUBSCRIPTION,
            'source_format' => ExternalSubscriptionSourceFormat::Incy->value,
            'source_url' => self::INCY_LINK,
            'filter_pattern' => '^(germany|france) \\d+$',
            'is_active' => true,
            'is_ready' => true,
        ]);

        $result = app(VlessExternalSubscriptionSyncService::class)->sync($subscription);

        Http::assertSent(fn (Request $request): bool => $request->url() === self::DECODED_SUBSCRIPTION_URL.self::HWID_QUERY
            && $this->hasIncyClientHeaders($request));

        $this->assertCount(2, $result->configs);
        $this->assertSame('Germany 1', $result->configs[0]->name);
        $this->assertSame('France 2', $result->configs[1]->name);
        $this->assertSame(
            'vless://uuid-1@de.example.com:443?type=tcp&security=reality#Germany 1',
            $result->configs[0]->url
        );
    }

    public function test_encoder_creates_links_accepted_by_the_existing_decoder(): void
    {
        config()->set('incy.keymat.remote_enabled', false);

        $url = 'https://vpn.example/connect-v2?token=uuid&format=json';
        $link = app(IncyCryptLinkEncoder::class)->encode($url, 'Oksana VPN v2');
        $decoded = app(IncyCryptLinkDecoder::class)->decode($link);

        $this->assertStringStartsWith('incy://crypt1/', $link);
        $this->assertSame($url, $decoded['url']);
        $this->assertSame('Oksana VPN v2', $decoded['name']);
    }

    public function test_sync_excludes_names_matching_the_exclusion_pattern(): void
    {
        Http::fake([
            'https://subscription.example.com/list'.self::HWID_QUERY => Http::response(base64_encode(
                "vless://uuid-1@de.example.com:443?type=tcp&security=reality#Germany 1\n".
                "vless://uuid-2@fr.example.com:443?type=tcp&security=reality#France 2\n".
                "vless://uuid-3@es.example.com:443?type=tcp&security=reality#Spain 3\n"
            )),
        ]);

        $subscription = VlessExternalSubscription::query()->create([
            'name' => 'Filtered subscription',
            'type' => VlessExternalSubscription::TYPE_SUBSCRIPTION,
            'source_format' => ExternalSubscriptionSourceFormat::Direct->value,
            'source_url' => 'https://subscription.example.com/list',
            'filter_pattern' => 'Germany|France',
            'except_pattern' => 'France',
            'is_active' => true,
            'is_ready' => true,
        ]);

        $result = app(VlessExternalSubscriptionSyncService::class)->sync($subscription);

        $this->assertCount(1, $result->configs);
        $this->assertSame('Germany 1', $result->configs[0]->name);
    }

    public function test_sync_sends_incy_client_headers_when_fetching_subscription_url(): void
    {
        Http::fake([
            'https://subscription.example.com/list'.self::HWID_QUERY => Http::response(base64_encode(
                "vless://uuid-headers@headers.example.com:443?type=tcp&security=reality#Headers\n"
            )),
        ]);

        $subscription = VlessExternalSubscription::query()->create([
            'name' => 'Header WL',
            'type' => VlessExternalSubscription::TYPE_SUBSCRIPTION,
            'source_format' => ExternalSubscriptionSourceFormat::Direct->value,
            'source_url' => 'https://subscription.example.com/list',
            'is_active' => true,
            'is_ready' => true,
        ]);

        app(VlessExternalSubscriptionSyncService::class)->sync($subscription);

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://subscription.example.com/list'.self::HWID_QUERY
                && $this->hasIncyClientHeaders($request);
        });
    }

    public function test_preview_preserves_query_parameters_and_existing_hwid(): void
    {
        $url = 'https://subscription.example.com/list?token=a%2Bb&filter=one&filter=two';
        $existing = $url.'&hwid=existing-device';
        $expected = $url.'&'.ltrim(self::HWID_QUERY, '?');
        Http::fake([
            $expected => Http::response('vless://uuid@headers.example.com:443?type=tcp#Added'),
            $existing => Http::response('vless://uuid@headers.example.com:443?type=tcp#Existing'),
        ]);

        $service = app(VlessExternalSubscriptionSyncService::class);
        foreach ([$url => 'Added', $existing => 'Existing'] as $source => $name) {
            $result = $service->preview([
                'type' => VlessExternalSubscription::TYPE_SUBSCRIPTION,
                'source_format' => ExternalSubscriptionSourceFormat::Direct,
                'source_url' => $source,
            ]);
            $this->assertSame($name, $result['filtered'][0]['name']);
        }

        Http::assertSent(fn (Request $request): bool => $request->url() === $expected
            && $this->hasIncyClientHeaders($request));
        Http::assertSent(fn (Request $request): bool => $request->url() === $existing
            && $this->hasIncyClientHeaders($request));
        Http::assertSentCount(2);
    }

    public function test_sync_stores_original_json_profile_from_json_subscription(): void
    {
        $profile = [
            'remarks' => 'JSON Germany',
            'geodata' => [
                'assets' => [['url' => 'https://assets.example.com/geosite.dat', 'file' => 'geosite.dat']],
            ],
            'routing' => [
                'balancers' => [[
                    'tag' => 'primary',
                    'selector' => ['proxy', 'direct'],
                ]],
            ],
            'outbounds' => [[
                'tag' => 'proxy',
                'protocol' => 'vless',
                'settings' => [
                    'vnext' => [[
                        'address' => 'json-de.example.com',
                        'port' => 443,
                        'users' => [[
                            'id' => 'json-uuid',
                            'encryption' => 'none',
                        ]],
                    ]],
                ],
                'streamSettings' => [
                    'network' => 'tcp',
                    'security' => 'reality',
                    'realitySettings' => [
                        'serverName' => 'www.example.com',
                    ],
                ],
            ]],
        ];

        Http::fake([
            'https://subscription.example.com/json'.self::HWID_QUERY => Http::response(base64_encode(json_encode([$profile], JSON_THROW_ON_ERROR))),
        ]);

        $subscription = VlessExternalSubscription::query()->create([
            'name' => 'JSON WL',
            'type' => VlessExternalSubscription::TYPE_SUBSCRIPTION,
            'source_format' => ExternalSubscriptionSourceFormat::Direct->value,
            'source_url' => 'https://subscription.example.com/json',
            'is_active' => true,
            'is_ready' => true,
        ]);

        $result = app(VlessExternalSubscriptionSyncService::class)->sync($subscription);

        $this->assertCount(1, $result->configs);
        $this->assertSame('JSON Germany', $result->configs[0]->name);
        $this->assertEquals($profile, $result->configs[0]->json);
        $this->assertSame('vless://json-uuid@json-de.example.com:443?type=tcp&encryption=none&security=reality&sni=www.example.com#JSON%20Germany', $result->configs[0]->url);
    }

    public function test_sync_resolves_https_page_that_redirects_to_incy_link(): void
    {
        Http::fake([
            self::KEYMAT_URL => Http::response($this->keymatSource()),
            self::REMOTE_INCY_REDIRECT_URL.self::HWID_QUERY => Http::response(
                '<meta http-equiv="refresh" content="0;url=\''.self::INCY_LINK.'\'" />'
            ),
            self::DECODED_SUBSCRIPTION_URL.self::HWID_QUERY => Http::response(base64_encode(
                "trojan://secret@de2.example.com:443?security=tls&type=tcp#Germany 2\n"
            )),
        ]);

        $subscription = VlessExternalSubscription::query()->create([
            'name' => 'INCY Redirect WL',
            'type' => VlessExternalSubscription::TYPE_SUBSCRIPTION,
            'source_format' => ExternalSubscriptionSourceFormat::Incy->value,
            'source_url' => self::REMOTE_INCY_REDIRECT_URL,
            'is_active' => true,
            'is_ready' => true,
        ]);

        $result = app(VlessExternalSubscriptionSyncService::class)->sync($subscription);

        $this->assertCount(1, $result->configs);
        $this->assertSame('Germany 2', $result->configs[0]->name);
        $this->assertSame('trojan', $result->configs[0]->protocol);

        Http::assertSent(function (Request $request): bool {
            return $request->url() === self::REMOTE_INCY_REDIRECT_URL.self::HWID_QUERY
                && $this->hasIncyClientHeaders($request);
        });
    }

    public function test_sync_falls_back_to_local_key_material_when_remote_source_is_unavailable(): void
    {
        Http::fake([
            self::KEYMAT_URL => Http::response('', 500),
            self::DECODED_SUBSCRIPTION_URL.self::HWID_QUERY => Http::response(base64_encode(
                "vless://uuid-3@fallback.example.com:443?type=tcp&security=reality#Fallback\n"
            )),
        ]);

        $subscription = VlessExternalSubscription::query()->create([
            'name' => 'INCY fallback WL',
            'type' => VlessExternalSubscription::TYPE_SUBSCRIPTION,
            'source_format' => ExternalSubscriptionSourceFormat::Incy->value,
            'source_url' => self::INCY_LINK,
            'is_active' => true,
            'is_ready' => true,
        ]);

        $result = app(VlessExternalSubscriptionSyncService::class)->sync($subscription);

        $this->assertCount(1, $result->configs);
        $this->assertSame('Fallback', $result->configs[0]->name);
    }

    private function keymatSource(): string
    {
        $kmA = base64_decode((string) config('incy.keymat.local_km_a_b64'), true);
        $kmB = base64_decode((string) config('incy.keymat.local_km_b_b64'), true);

        $this->assertNotFalse($kmA);
        $this->assertNotFalse($kmB);

        $a = str_repeat("\0", 1024).$kmA;
        $b = str_repeat("\0", 2048).$kmB;

        return sprintf(
            "export const KEYMAT_A_B64 = '%s';\nexport const KEYMAT_B_B64 = '%s';\n",
            base64_encode($a),
            base64_encode($b),
        );
    }

    private function hasIncyClientHeaders(Request $request): bool
    {
        foreach (ExternalSubscriptionPullHeaders::HEADERS as $name => $value) {
            if ($request->header($name) !== [$value]) {
                return false;
            }
        }

        return $request->header('User-Agent') === ['INCY/2.4.5/macos CFNetwork/3896.200.61 Darwin/27.2.0']
            && $request->header('x-ver-os') === ['27.2']
            && $request->hasHeader('If-None-Match');
    }
}
