<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\XrayGeodataBuilder;
use App\Models\XrayRoutingGeodata;
use App\Services\Geodata\GeodataSources;
use App\Services\Geodata\GeodataWire;
use App\Services\Subscriptions\ConnectJsonProfileSettingsProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class GeodataBuilderTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = storage_path('framework/testing/geodata-'.bin2hex(random_bytes(6)));
        config(['geodata.storage_path' => $this->directory, 'app.url' => 'https://panel.example']);
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_community_geoip_accepts_a_verified_release_above_sixteen_mib(): void
    {
        $bytes = str_repeat('x', 17 * 1024 * 1024);
        $url = 'https://github.com/v2fly/geoip/releases/download/v1/geoip.dat';
        Http::fake([
            'https://api.github.com/repos/v2fly/geoip/releases/latest' => Http::response([
                'tag_name' => 'v1',
                'assets' => [['name' => 'geoip.dat', 'size' => strlen($bytes), 'digest' => 'sha256:'.hash('sha256', $bytes)]],
            ]),
            $url => Http::response($bytes),
        ]);
        $source = app(GeodataSources::class)->fetch('community-ip');
        $this->assertSame(strlen($bytes), strlen($source['bytes']));
        $this->assertSame(hash('sha256', $bytes), $source['metadata']['sha256']);
        $this->assertStringContainsString('CC-BY-SA-4.0', $source['metadata']['license']);
    }

    public function test_create_build_publish_and_rollback_preserve_immutable_versions(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->post(route('xray-geodata.builders.store'), $this->definition())
            ->assertRedirect();
        $builder = XrayGeodataBuilder::query()->sole();
        $this->get(route('xray-geodata.builders.edit', $builder))
            ->assertInertia(fn (Assert $page) => $page->component('XrayGeodata/Builder')->where('resource.name', 'Test set'));
        $this->post(route('xray-geodata.builders.build', $builder))->assertSessionHasNoErrors();
        $first = $builder->versions()->sole();
        $this->assertSame(2, $first->manifest['categories']['geosite']['custom-sites']);
        $this->assertSame(1, $first->manifest['categories']['geoip']['custom-ips']);
        $asset = route('xray-geodata.download', [$builder, $first->version, 'geosite.dat']);
        $this->get($asset)->assertNotFound();
        $this->assertDatabaseCount('xray_routing_geodata', 0);
        $publish = route('xray-geodata.builders.publish', [$builder, $first->version]);
        $this->post($publish, [])->assertSessionHasErrors('confirm_publication');
        $this->post($publish, ['confirm_publication' => true])->assertSessionHasNoErrors();
        $builder->refresh();
        $source = XrayRoutingGeodata::query()->sole();
        $this->assertSame($source->id, $builder->geodata_id);
        $this->assertSame($first->version, $builder->published_version);
        $this->assertStringContainsString($first->version.'/geosite.dat', $source->geosite_url);
        $this->get($asset)->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
        $this->get(route('xray-geodata.index'))->assertInertia(fn (Assert $page) => $page
            ->where('builders.0.name', 'Test set')->where('geodata.0.is_generated', true));
        $this->get(route('xray-geodata.edit', $source))->assertRedirect(route('xray-geodata.builders.edit', $builder));
        $this->get(route('xray-custom-configs.create'))->assertInertia(fn (Assert $page) => $page->where('geodata.0.id', $source->id));
        $profileAssets = app(ConnectJsonProfileSettingsProvider::class)->geodataFromSettings($source)['assets'];
        $this->assertContains($source->geosite_url, array_column($profileAssets, 'url'));

        $this->post(route('xray-geodata.builders.build', $builder))->assertSessionHasNoErrors();
        $this->assertSame(1, $builder->versions()->count());
        $changed = $this->definition();
        $changed['categories'][0]['rules'] .= "\ndomain:new.example";
        $this->put(route('xray-geodata.builders.update', $builder), $changed)->assertSessionHasNoErrors();
        $this->post(route('xray-geodata.builders.build', $builder))->assertSessionHasNoErrors();
        $second = $builder->versions()->latest('id')->firstOrFail();
        $this->assertNotSame($first->version, $second->version);
        $this->assertSame($first->version, $builder->fresh()->published_version);
        $this->post(route('xray-geodata.builders.publish', [$builder, $second->version]), ['confirm_publication' => true])->assertSessionHasNoErrors();
        $this->assertSame($second->version, $builder->fresh()->published_version);
        $this->assertSame($source->id, $builder->fresh()->geodata_id);
        $this->get($asset)->assertOk();
        $this->post($publish, ['confirm_publication' => true])->assertSessionHasNoErrors();
        $this->assertSame($first->version, $builder->fresh()->published_version);
        $this->assertStringContainsString($first->version, $source->fresh()->geosite_url);

        $this->delete(route('xray-geodata.destroy', $source))->assertSessionHasErrors('geodata');
        $this->assertDatabaseHas('xray_routing_geodata', ['id' => $source->id]);
        Auth::logout();
        $this->get($asset)->assertOk();
        $this->get(route('xray-geodata.builders.manifest', [$builder, $first->version]))->assertRedirect(route('login'));
    }

    public function test_inheritance_source_priority_checksum_and_failed_build_keep_last_good_version(): void
    {
        $wire = app(GeodataWire::class);
        $base = $wire->category('BASE', [$wire->domain('domain:base.example')]);
        $baseData = $wire->encode(['BASE' => $base]);
        $newData = $wire->encode([
            'BASE' => $wire->category('BASE', [$wire->domain('domain:other.example')]),
            'EXTRA' => $wire->category('EXTRA', [$wire->domain('full:extra.example')]),
        ]);
        $fixtures = [
            'https://api.github.com/repos/hydraponique/roscomvpn-geosite/releases/latest' => Http::response($this->release('geosite.dat', $baseData)),
            'https://github.com/hydraponique/roscomvpn-geosite/releases/download/v1/geosite.dat' => Http::response($baseData),
            'https://api.github.com/repos/v2fly/domain-list-community/releases/latest' => Http::response($this->release('dlc.dat', $newData)),
            'https://github.com/v2fly/domain-list-community/releases/download/v1/dlc.dat' => Http::response($newData),
        ];
        Http::preventStrayRequests();
        Http::fake($fixtures);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $settings = $this->definition();
        $settings['sources'] = [
            ['key' => 'community-site', 'categories' => 'base,extra'],
            ['key' => 'roscom-site', 'categories' => ''],
        ];
        $settings['categories'][0]['rules'] = "include:base\ninclude:extra\ndomain:base.example";
        $this->post(route('xray-geodata.builders.store'), $settings)->assertSessionHasNoErrors();
        $builder = XrayGeodataBuilder::query()->sole();
        $this->post(route('xray-geodata.builders.build', $builder))->assertSessionHasNoErrors();
        $version = $builder->versions()->sole();
        $actual = $wire->decode(file_get_contents($this->directory.'/'.$builder->id.'/'.$version->version.'/geosite.dat'));
        $this->assertSame($base, $actual['BASE']);
        $this->assertCount(2, $wire->members($actual['CUSTOM-SITES']));
        $this->assertSame('v1', $version->manifest['sources']['roscom-site']['tag']);
        $this->post(route('xray-geodata.builders.publish', [$builder, $version->version]), ['confirm_publication' => true])->assertSessionHasNoErrors();

        $settings['categories'][0]['rules'] = 'include:missing';
        $this->put(route('xray-geodata.builders.update', $builder), $settings)->assertSessionHasNoErrors();
        $this->post(route('xray-geodata.builders.build', $builder))->assertSessionHasErrors('build');
        $this->assertSame($version->version, $builder->fresh()->published_version);
        $this->assertStringContainsString('missing', $builder->fresh()->last_error);
        $this->assertSame(1, $builder->versions()->count());
        $this->get(route('xray-geodata.download', [$builder, $version->version, 'geosite.dat']))->assertOk();
    }

    public function test_custom_cycles_and_invalid_cidr_rejected_and_non_admin_forbidden(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false]));
        $this->get(route('xray-geodata.builders.create'))->assertForbidden();
        $this->post(route('xray-geodata.builders.store'), $this->definition())->assertForbidden();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $settings = $this->definition();
        $settings['categories'][0]['rules'] = 'include:custom-sites';
        $this->post(route('xray-geodata.builders.store'), $settings)->assertSessionHasNoErrors();
        $builder = XrayGeodataBuilder::query()->sole();
        $this->post(route('xray-geodata.builders.build', $builder))->assertSessionHasErrors('build');
        $this->assertStringContainsString('Циклическая', $builder->fresh()->last_error);
        $this->assertSame(0, $builder->versions()->count());

        $settings = $this->definition();
        $settings['categories'][1]['rules'] = '192.0.2.1/24';
        $this->put(route('xray-geodata.builders.update', $builder), $settings)->assertSessionHasNoErrors();
        $this->post(route('xray-geodata.builders.build', $builder))->assertSessionHasErrors('build');
        $this->assertStringContainsString('CIDR', $builder->fresh()->last_error);
        $this->assertSame(0, $builder->versions()->count());
    }

    public function test_source_catalog_numeric_tags_and_bad_checksum(): void
    {
        $wire = app(GeodataWire::class);
        $bytes = $wire->encode([
            '163' => $wire->category('163', [$wire->domain('domain:example.org')]),
        ]);
        $url = 'https://github.com/v2fly/domain-list-community/releases/download/v1/dlc.dat';
        $api = 'https://api.github.com/repos/v2fly/domain-list-community/releases/latest';
        Http::preventStrayRequests();
        Http::fake([
            $api => Http::response($this->release('dlc.dat', $bytes)),
            $url => Http::sequence()->push($bytes)->push($bytes)->push(str_repeat('x', strlen($bytes))),
        ]);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Cache::forget('geodata-source-catalog:community-site');
        $this->getJson(route('xray-geodata.builders.source', 'community-site'))->assertOk()
            ->assertJsonPath('available.163', 1)->assertJsonPath('tag', 'v1');
        $this->getJson(route('xray-geodata.builders.source', 'not-an-allowed-source'))->assertNotFound();
        $settings = $this->definition();
        $settings['sources'] = [['key' => 'community-site', 'categories' => '163']];
        $settings['categories'][0]['rules'] = 'include:163';
        $this->post(route('xray-geodata.builders.store'), $settings)->assertSessionHasNoErrors();
        $builder = XrayGeodataBuilder::query()->sole();
        $this->post(route('xray-geodata.builders.build', $builder))->assertSessionHasNoErrors();
        $this->assertSame(1, $builder->versions()->sole()->manifest['categories']['geosite']['custom-sites']);

        Cache::forget('geodata-source-catalog:community-site');
        $this->getJson(route('xray-geodata.builders.source', 'community-site'))->assertStatus(422)
            ->assertJsonPath('message', 'Контрольная сумма не совпала: V2Fly GeoSite.');
    }

    public function test_universal_preset_creates_a_draft_once_and_preserves_user_edits(): void
    {
        $this->artisan('geodata:prepare-oksana', ['--without-build' => true])->assertSuccessful();
        $builder = XrayGeodataBuilder::query()->sole();
        $this->assertSame('Oksana Universal', $builder->name);
        $categories = collect($builder->categories)->keyBy(fn (array $category): string => $category['kind'].':'.$category['name']);
        $this->assertStringContainsString('include:category-ru', $categories['geosite:oksana-direct']['rules']);
        $this->assertStringContainsString('include:private', $categories['geoip:oksana-direct']['rules']);
        $this->assertStringNotContainsString('include:whitelist', $categories['geoip:oksana-direct']['rules']);
        $this->assertStringNotContainsString('include:oksana-direct', $categories['geosite:oksana-all']['rules']);
        $this->assertNull($builder->published_version);
        $builder->update(['description' => 'My edits']);
        $this->artisan('geodata:prepare-oksana', ['--without-build' => true])->assertSuccessful();
        $this->assertSame('My edits', $builder->fresh()->description);
        $this->assertDatabaseCount('xray_geodata_builders', 1);
    }

    private function definition(): array
    {
        return [
            'name' => 'Test set', 'description' => 'Test only', 'sources' => [],
            'categories' => [
                ['kind' => 'geosite', 'name' => 'custom-sites', 'rules' => "domain:example.org\nfull:api.example.org\ndomain:example.org"],
                ['kind' => 'geoip', 'name' => 'custom-ips', 'rules' => '192.0.2.0/24'],
            ],
            'auto_update' => false,
        ];
    }

    private function release(string $asset, string $bytes): array
    {
        return [
            'tag_name' => 'v1',
            'assets' => [['name' => $asset, 'size' => strlen($bytes), 'digest' => 'sha256:'.hash('sha256', $bytes)]],
        ];
    }
}
