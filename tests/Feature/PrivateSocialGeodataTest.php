<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTOs\Subscription\SubscriptionBuildResult;
use App\Models\SubscriptionType;
use App\Models\SubscriptionTypeItem;
use App\Models\User;
use App\Models\XrayCustomConfig;
use App\Models\XrayGeodataBuilder;
use App\Models\XrayGeodataTestGrant;
use App\Models\XrayRouting;
use App\Services\Geodata\GeodataBuildService;
use App\Services\Geodata\PrivateSocialTestService;
use App\Services\Subscriptions\Builders\ConnectJsonBuilder;
use App\Services\Subscriptions\ConnectJsonProfileOrderer;
use App\Services\Subscriptions\ConnectJsonProfileSettingsProvider;
use App\Services\Subscriptions\XrayCustomConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Mockery;
use Tests\TestCase;

final class PrivateSocialGeodataTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = storage_path('framework/testing/private-geo-'.bin2hex(random_bytes(6)));
        config(['geodata.storage_path' => $this->directory, 'app.url' => 'https://panel.example']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_private_profile_then_signed_dat_only_for_valid_grant_and_correct_user(): void
    {
        $owner = User::factory()->create(['is_admin' => true]);
        $owner->subscriptions()->create([
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(), 'price' => 0, 'source' => 'test',
        ]);
        $other = User::factory()->create();
        $health = User::factory()->create(['is_health_check_user' => true]);
        $source = XrayCustomConfig::query()->create([
            'name' => 'Original', 'slug' => 'original', 'is_active' => true, 'is_public' => true,
            'is_free' => false, 'output_format' => 'json',
        ]);
        $source->outboundGroups()->create(['name' => 'Social', 'tag' => 'social-vpn', 'strategy' => 'leastPing', 'is_active' => true, 'sort_order' => 0]);
        $originalRule = XrayRouting::query()->create(['name' => 'Original rule', 'source' => 'custom_site', 'rules' => [['type' => 'field', 'network' => 'tcp,udp', 'outboundTag' => 'direct']], 'is_active' => true]);
        $source->siteRoutings()->attach($originalRule, ['mode' => 'grouped', 'sort_order' => 0]);
        $type = SubscriptionType::query()->create([
            'name' => 'app-test', 'slug' => 'app-test', 'kind' => 'connect_v2', 'format' => 'json',
            'is_active' => true, 'requires_user_token' => true,
        ]);
        $version = $this->buildDraft();
        $profiles = Mockery::mock(XrayCustomConfigService::class);
        $profiles->shouldReceive('build')->once()->andReturnUsing(function (User $user, XrayCustomConfig $profile): SubscriptionBuildResult {
            return new SubscriptionBuildResult(json_encode([[
                'remarks' => $profile->name,
                'geodata' => app(ConnectJsonProfileSettingsProvider::class)->geodataFromSettings($profile->geodata, $profile->id),
                'routing' => ['rules' => $profile->siteRoutings()->sole()->rules],
            ]], JSON_THROW_ON_ERROR), 'application/json', 'json');
        });
        $this->app->instance(XrayCustomConfigService::class, $profiles);
        $profile = app(PrivateSocialTestService::class)->create($source, $owner, $type, $version);
        $grant = XrayGeodataTestGrant::query()->sole();
        $this->assertFalse($profile->is_public);
        $this->assertFalse($profile->is_free);
        $this->assertFalse($profile->include_in_legacy);
        $this->assertTrue($profile->is_active);
        $this->assertSame([$owner->id], $profile->userAssignments()->pluck('user_id')->all());
        $this->assertSame([$profile->id], $type->items()->where('source_type', SubscriptionTypeItem::SOURCE_XRAY_CUSTOM_CONFIG)->pluck('source_id')->all());
        $this->assertSame([$originalRule->id], $source->siteRoutings()->pluck('xray_routings.id')->all());
        $this->assertTrue($source->fresh()->is_public);
        $this->assertFalse($grant->resource->is_active);
        $this->assertNull($version->fresh()->published_at);
        $this->assertNull(app(ConnectJsonProfileSettingsProvider::class)->geodataFromSettings($grant->resource, $source->id));
        $this->assertNull(app(ConnectJsonProfileSettingsProvider::class)->geodataFromAssets($grant->resource->assets));

        $signed = $grant->resource->geosite_url;
        $relative = parse_url($signed, PHP_URL_PATH).'?'.parse_url($signed, PHP_URL_QUERY);
        $this->get($relative)->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
        $this->get(parse_url($signed, PHP_URL_PATH))->assertForbidden();
        $this->get(route('xray-geodata.download', [$version->builder_id, $version->version, 'geosite.dat']))->assertNotFound();

        $builder = Mockery::mock(ConnectJsonBuilder::class);
        $builder->shouldReceive('buildForCustomConfig')->once()
            ->andReturn(new SubscriptionBuildResult('[{"remarks":"Тест. Соцсети"}]', 'application/json', 'json'));
        $orderer = app(ConnectJsonProfileOrderer::class);
        foreach ([$owner, $other, $health] as $user) {
            $result = $orderer->build($builder, [], [], $user, customConfigIds: [$profile->id]);
            $this->assertSame($user->id === $owner->id ? [['remarks' => 'Тест. Соцсети']] : [], json_decode($result->content, true));
        }

        $profile->userAssignments()->create(['user_id' => $other->id]);
        $this->get($relative)->assertForbidden();
        $profile->userAssignments()->where('user_id', $other->id)->delete();
        $this->travel(8)->days();
        $this->get($relative)->assertForbidden();
        $result = $orderer->build($builder, [], [], $owner, customConfigIds: [$profile->id]);
        $this->assertSame([], json_decode($result->content, true));
    }

    private function buildDraft(): \App\Models\XrayGeodataVersion
    {
        $builder = XrayGeodataBuilder::query()->create([
            'name' => 'Fixture', 'sources' => [],
            'categories' => [
                ['kind' => 'geosite', 'name' => 'private', 'rules' => 'domain:local.example'],
                ['kind' => 'geosite', 'name' => 'oksana-all', 'rules' => 'domain:example.org'],
                ['kind' => 'geosite', 'name' => 'oksana-ipcheck', 'rules' => 'domain:myip.com'],
                ['kind' => 'geoip', 'name' => 'private', 'rules' => '10.0.0.0/8'],
                ['kind' => 'geoip', 'name' => 'oksana-telegram', 'rules' => '192.0.2.0/24'],
            ],
        ]);

        return app(GeodataBuildService::class)->build($builder);
    }
}
