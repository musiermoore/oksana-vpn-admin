<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\CheckAssembledSubscriptionProfileJob;
use App\Jobs\CheckSubscriptionProfilesHealthJob;
use App\Jobs\CheckXrayInboundHealthJob;
use App\Models\SubscriptionProfileHealthCheck;
use App\Models\SubscriptionType;
use App\Models\User;
use App\Models\VlessExternalSubscription;
use App\Models\XrayCustomConfig;
use App\Services\Subscriptions\SubscriptionTypeBuilderService;
use App\Services\InboundHealthCheckScheduler;
use App\Services\SubscriptionHealthExpectation;
use App\Services\SubscriptionHealthOverview;
use App\Services\SubscriptionHealthTests;
use App\Services\SubscriptionProfileHealthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class AssembledSubscriptionHealthTest extends TestCase
{
    use RefreshDatabase;

    private function type(string $slug, bool $active = true, string $format = 'json'): SubscriptionType
    {
        return SubscriptionType::query()->create([
            'name' => ucfirst($slug), 'slug' => $slug, 'kind' => 'connect', 'format' => $format,
            'is_active' => $active, 'requires_user_token' => false, 'show_expired_placeholder' => false,
        ]);
    }

    private function source(string $name): VlessExternalSubscription
    {
        $uri = 'vless://'.fake()->uuid().'@example.com:443?type=tcp#'.rawurlencode($name);
        $source = VlessExternalSubscription::query()->create([
            'name' => $name, 'connect_name_prefix' => $name, 'type' => VlessExternalSubscription::TYPE_DIRECT,
            'source_url' => $uri, 'is_free' => true, 'is_active' => true, 'is_ready' => true,
        ]);
        $source->configs()->create([
            'config_key' => fake()->uuid(), 'name' => $name, 'normalized_name' => strtolower($name),
            'protocol' => 'vless', 'url' => $uri, 'sort_order' => 0,
        ]);
        return $source;
    }

    public function test_only_assembled_active_subscriptions_are_queued_and_overrides_are_used(): void
    {
        Queue::fake();
        SubscriptionType::query()->update(['is_active' => false]);
        $selected = $this->source('Germany');
        $selected->update(['health_check_enabled' => true]);
        $disabled = $this->source('Disabled');
        $unused = $this->source('Unused');
        $type = $this->type('assembled');
        $uri = $this->type('uri-only', format: 'uri');
        $inactive = $this->type('inactive', false);
        foreach ([$type, $uri, $inactive] as $entry) {
            $entry->items()->create(['source_type' => 'external_subscription', 'source_id' => $selected->id, 'sort_order' => 0, 'is_enabled' => true]);
        }
        $type->items()->create(['source_type' => 'external_subscription', 'source_id' => $disabled->id, 'sort_order' => 1, 'is_enabled' => false]);

        app(SubscriptionProfileHealthService::class)->check();

        Queue::assertPushed(CheckAssembledSubscriptionProfileJob::class, 2);
        Queue::assertPushed(CheckAssembledSubscriptionProfileJob::class, fn ($job) => $job->typeId === $type->id && $job->mode === 'json-profile' && $job->subject['remarks'] === 'Germany');
        Queue::assertPushed(CheckAssembledSubscriptionProfileJob::class, fn ($job) => $job->typeId === $uri->id && $job->mode === 'connect-node' && $job->subject->serverName === 'Germany');
        $this->assertDatabaseMissing('subscription_profile_health_checks', ['name' => 'Disabled']);
        $this->assertDatabaseMissing('subscription_profile_health_checks', ['name' => 'Unused']);
        $this->assertDatabaseMissing('subscription_profile_health_checks', ['flow' => 'subscription:'.$inactive->id]);
        $row = SubscriptionProfileHealthCheck::query()->where('flow', 'subscription:'.$type->id)->sole();
        $row->update(['status' => 'healthy', 'checked_at' => now(), 'results' => ['sample' => ['ok' => true]]]);
        $oldToken = $row->run_token;
        Queue::fake();
        app(SubscriptionProfileHealthService::class)->check();
        $row->refresh();
        $this->assertSame('healthy', $row->status);
        $this->assertNotSame($oldToken, $row->run_token);
        $oldJob = new CheckAssembledSubscriptionProfileJob($type->id, $row->profile_key, $oldToken, 'json-profile', [], [], []);
        $oldJob->failed(null);
        $this->assertSame('healthy', $row->fresh()->status);

        $override = [['name' => 'Telegram', 'url' => 'https://telegram.org/', 'expectation' => 'open']];
        $type->update(['health_overrides' => [$row->profile_key => $override]]);
        Queue::fake();
        app(SubscriptionProfileHealthService::class)->check();
        Queue::assertPushed(CheckAssembledSubscriptionProfileJob::class, fn ($job) =>
            $job->typeId === $type->id && $job->tests == $override && $job->profileKey === $row->profile_key);
        Queue::assertPushed(CheckAssembledSubscriptionProfileJob::class, fn ($job) =>
            $job->typeId === $uri->id && $job->tests === SubscriptionHealthTests::DEFAULTS);
    }

    public function test_disabled_external_sources_remain_in_output_but_are_not_probed(): void
    {
        Queue::fake();
        SubscriptionType::query()->update(['is_active' => false]);
        $enabled = $this->source('Same name');
        $disabled = $this->source('Same name');
        $enabled->update(['health_check_enabled' => true]);
        $this->assertFalse($disabled->fresh()->health_check_enabled);

        $json = $this->type('json-health');
        $uri = $this->type('uri-health', format: 'uri');
        $builder = app(SubscriptionTypeBuilderService::class);
        foreach ([$json, $uri] as $type) {
            foreach ([$disabled, $enabled] as $order => $source) {
                $type->items()->create(['source_type' => 'external_subscription', 'source_id' => $source->id, 'sort_order' => $order]);
            }
        }

        $jsonOutput = $builder->buildStatic($json->fresh());
        $uriOutput = $builder->buildStatic($uri->fresh());
        $this->assertCount(2, json_decode($jsonOutput->content, true));
        $this->assertCount(2, explode("\n", base64_decode($uriOutput->content)));
        $this->assertSame([[$disabled->id], [$enabled->id]], $jsonOutput->externalSubscriptionIdsByProfile);
        $this->assertSame([[$disabled->id], [$enabled->id]], $uriOutput->externalSubscriptionIdsByProfile);

        app(SubscriptionProfileHealthService::class)->check();

        Queue::assertPushed(CheckAssembledSubscriptionProfileJob::class, 2);
        Queue::assertNotPushed(CheckAssembledSubscriptionProfileJob::class, fn ($job) =>
            in_array($disabled->id, $job->externalSubscriptionIds, true));
        $job = Queue::pushed(CheckAssembledSubscriptionProfileJob::class)->first();
        $enabled->update(['health_check_enabled' => false]);
        app()->call([$job, 'handle']);
        $this->assertDatabaseMissing('subscription_profile_health_checks', ['flow' => 'subscription:'.$job->typeId, 'profile_key' => $job->profileKey]);

        Queue::fake();
        app(SubscriptionProfileHealthService::class)->check();
        Queue::assertNotPushed(CheckAssembledSubscriptionProfileJob::class);
        $this->assertSame($jsonOutput->content, $builder->buildStatic($json->fresh())->content);
        $this->assertSame($uriOutput->content, $builder->buildStatic($uri->fresh())->content);
    }

    public function test_combined_profile_requires_every_external_source_to_opt_in(): void
    {
        Queue::fake();
        SubscriptionType::query()->update(['is_active' => false]);
        $enabled = $this->source('Enabled');
        $disabled = $this->source('Disabled');
        $enabled->update(['health_check_enabled' => true]);

        $config = XrayCustomConfig::query()->create([
            'name' => 'Combined', 'slug' => 'combined-health', 'configuration_type' => 'external_subscription',
            'external_mode' => 'combined', 'output_format' => 'json', 'external_subscription_ids' => [$enabled->id, $disabled->id],
            'is_active' => true, 'is_public' => true, 'is_free' => true, 'include_in_legacy' => false,
        ]);
        $type = $this->type('combined-health');
        $type->update(['kind' => 'connect_free']);
        $user = app(\App\Services\HealthCheckUserService::class)->get();
        $config->userAssignments()->create(['user_id' => $user->id]);
        $type->items()->create(['source_type' => 'xray_custom_config', 'source_id' => $config->id, 'sort_order' => 0, 'is_free' => true]);

        $builder = app(SubscriptionTypeBuilderService::class);
        $before = $builder->buildStatic($type->fresh());
        $this->assertCount(1, json_decode($before->content, true));
        $this->assertEqualsCanonicalizing([$enabled->id, $disabled->id], $before->externalSubscriptionIdsByProfile[0]);
        app(SubscriptionProfileHealthService::class)->check();
        Queue::assertNotPushed(CheckAssembledSubscriptionProfileJob::class);

        $disabled->update(['health_check_enabled' => true]);
        Queue::fake();
        app(SubscriptionProfileHealthService::class)->check();
        Queue::assertPushed(CheckAssembledSubscriptionProfileJob::class, 1);
        $this->assertSame($before->content, $builder->buildStatic($type->fresh())->content);
    }

    public function test_token_subscription_per_node_config_preserves_source_identity(): void
    {
        Queue::fake();
        SubscriptionType::query()->update(['is_active' => false]);
        $enabled = $this->source('Enabled');
        $disabled = $this->source('Disabled');
        $enabled->update(['health_check_enabled' => true]);

        foreach (['json', 'uri'] as $format) {
            $config = XrayCustomConfig::query()->create([
                'name' => 'Per node '.$format, 'slug' => 'per-node-'.$format, 'configuration_type' => 'external_subscription',
                'external_mode' => 'per_node', 'output_format' => $format, 'external_subscription_ids' => [$enabled->id, $disabled->id],
                'is_active' => true, 'is_public' => true, 'is_free' => true, 'include_in_legacy' => false,
            ]);
            $type = $this->type('per-node-'.$format, format: $format);
            $type->update(['requires_user_token' => true]);
            $type->items()->create(['source_type' => 'xray_custom_config', 'source_id' => $config->id, 'sort_order' => 0, 'is_free' => true]);

            $user = app(\App\Services\HealthCheckUserService::class)->get();
            $result = app(SubscriptionTypeBuilderService::class)->build($user, $type->fresh());
            $this->assertEqualsCanonicalizing([[$enabled->id], [$disabled->id]], $result->externalSubscriptionIdsByProfile);
        }

        app(SubscriptionProfileHealthService::class)->check();

        Queue::assertPushed(CheckAssembledSubscriptionProfileJob::class, 2);
        Queue::assertNotPushed(CheckAssembledSubscriptionProfileJob::class, fn ($job) =>
            $job->externalSubscriptionIds !== [$enabled->id]);
    }

    public function test_pre_upgrade_queued_job_without_source_metadata_is_discarded(): void
    {
        $type = $this->type('old-job');
        $token = fake()->uuid();
        $key = str_repeat('e', 64);
        SubscriptionProfileHealthCheck::query()->create([
            'flow' => 'subscription:'.$type->id, 'profile_key' => $key,
            'name' => 'Old job', 'status' => 'pending', 'run_token' => $token,
        ]);

        $job = new CheckAssembledSubscriptionProfileJob($type->id, $key, $token, 'json-profile', [], []);
        app()->call([$job, 'handle']);

        $this->assertDatabaseMissing('subscription_profile_health_checks', ['profile_key' => $key]);
    }

    public function test_scheduler_queues_assembled_check_without_direct_source_probes(): void
    {
        Bus::fake();
        SubscriptionType::query()->update(['is_active' => false]);
        $this->type('assembled');
        $this->assertSame(1, app(InboundHealthCheckScheduler::class)->dispatch());
        Bus::assertDispatched(CheckSubscriptionProfilesHealthJob::class);
        Bus::assertNotDispatched(CheckXrayInboundHealthJob::class);
    }

    public function test_admin_can_save_default_and_override_reset_and_summary_only_counts_current_subscriptions(): void
    {
        SubscriptionType::query()->update(['is_active' => false]);
        $admin = User::factory()->create(['is_admin' => true]);
        $type = $this->type('health-summary');
        $key = str_repeat('a', 64);
        $tests = [['name' => 'Telegram', 'url' => 'https://telegram.org/', 'expectation' => 'open']];
        foreach ([$key => 'healthy', str_repeat('b', 64) => 'unhealthy', str_repeat('c', 64) => 'warning'] as $profileKey => $status) {
            SubscriptionProfileHealthCheck::query()->create([
                'flow' => 'subscription:'.$type->id, 'profile_key' => $profileKey, 'name' => 'Germany node',
                'group_name' => 'Germany', 'status' => $status, 'checked_at' => now(),
                'run_token' => fake()->uuid(),
            ]);
        }
        SubscriptionProfileHealthCheck::query()->create(['flow' => 'connect', 'profile_key' => 'old', 'name' => 'Legacy', 'status' => 'unhealthy']);
        $messages = app(SubscriptionHealthOverview::class)->telegramMessages(false);
        $this->assertSame(['<b>Подписка Health-summary</b> 1/3'."\n".'⚠️ Germany - 1/3'], $messages);
        $this->actingAs($admin)->get(route('xray-inbound-health.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('XrayInboundHealth/Index')->has('subscriptions', 1)->has('subscriptions.0.profiles', 3));
        $route = route('xray-inbound-health.tests', $type);
        $this->put($route, ['tests' => $tests])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEquals($tests, $type->fresh()->health_tests);
        $this->put($route, ['profile_key' => $key, 'tests' => [['name' => 'WhatsApp', 'url' => 'https://whatsapp.com/', 'expectation' => 'blocked']]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('blocked', $type->fresh()->health_overrides[$key][0]['expectation']);
        $this->assertDatabaseHas('subscription_profile_health_checks', ['profile_key' => $key, 'run_token' => null, 'status' => 'unknown']);
        $this->put($route, ['profile_key' => $key, 'inherit' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([], $type->fresh()->health_overrides);
        $this->put($route, ['tests' => [['name' => 'Internal', 'url' => 'https://127.0.0.1/', 'expectation' => 'direct']]])
            ->assertSessionHasErrors('tests.0.url');
    }

    public function test_expectations_distinguish_direct_route_expected_block_and_broken_tunnel(): void
    {
        $outbounds = [['tag' => 'direct', 'protocol' => 'freedom'], ['tag' => 'proxy', 'protocol' => 'vless'], ['tag' => 'block', 'protocol' => 'blackhole']];
        $this->assertSame('direct', SubscriptionHealthExpectation::outboundForHost('2026/12/25 from tcp:127.0.0.1:12345 accepted tcp:myip.com:443 [socks >> direct]', 'myip.com'));
        $this->assertNull(SubscriptionHealthExpectation::outboundForHost('accepted tcp:evilmyip.com:443 [socks >> direct]', 'myip.com'));
        $direct = ['name' => 'IP', 'expectation' => 'direct'];
        $blocked = ['name' => 'WA', 'expectation' => 'blocked'];
        $open = ['name' => 'Telegram', 'expectation' => 'open'];
        $this->assertTrue(SubscriptionHealthExpectation::evaluate($direct, ['status' => 200, 'outbound' => 'direct'], $outbounds)['ok']);
        $this->assertFalse(SubscriptionHealthExpectation::evaluate($direct, ['status' => 200, 'outbound' => 'proxy'], $outbounds)['ok']);
        $this->assertFalse(SubscriptionHealthExpectation::evaluate($direct, ['status' => 200], $outbounds)['ok']);
        $failure = SubscriptionHealthExpectation::evaluate($blocked, ['status' => null], $outbounds);
        $this->assertSame('unhealthy', SubscriptionHealthExpectation::summarize([$failure])['status']);
        $success = SubscriptionHealthExpectation::evaluate($open, ['status' => 200], $outbounds);
        $this->assertSame('healthy', SubscriptionHealthExpectation::summarize([$failure, $success])['status']);
        $this->assertFalse(SubscriptionHealthExpectation::evaluate($blocked, ['status' => 200, 'outbound' => 'block'], $outbounds)['ok']);
        $this->assertTrue(SubscriptionHealthExpectation::evaluate($blocked, ['status' => null, 'outbound' => 'block'], $outbounds)['ok']);
    }
    public function test_expected_xray_rejection_is_saved_without_reporting_an_application_exception(): void
    {
        \Illuminate\Support\Facades\Exceptions::fake();
        \Illuminate\Support\Facades\Http::fake();
        $type = $this->type('xray-invalid');
        $token = fake()->uuid();
        $key = str_repeat('d', 64);
        SubscriptionProfileHealthCheck::query()->create([
            'flow' => 'subscription:'.$type->id, 'profile_key' => $key,
            'name' => 'Invalid geosite', 'status' => 'pending', 'run_token' => $token,
        ]);
        $job = new CheckAssembledSubscriptionProfileJob($type->id, $key, $token, 'json-profile', [
            'outbounds' => [['tag' => 'direct', 'protocol' => 'freedom', 'settings' => (object) []]],
            'routing' => ['rules' => [['type' => 'field', 'domain' => ['geosite:oksana-test-never-exists'], 'outboundTag' => 'direct']]],
        ], [['name' => 'Telegram', 'url' => 'https://telegram.org/', 'expectation' => 'open']], []);

        app()->call([$job, 'handle']);
        $row = SubscriptionProfileHealthCheck::query()->where('profile_key', $key)->sole();
        $this->assertSame('unhealthy', $row->status);
        $this->assertStringContainsString('geosite:oksana-test-never-exists', $row->error);
        $this->assertStringContainsString('geosite.dat', $row->error);
        $this->assertNotNull($row->checked_at);
        \Illuminate\Support\Facades\Exceptions::assertNothingReported();
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_summary_job_sends_png_and_renderer_preserves_every_group_across_pages(): void
    {
        Queue::fake();
        config(['services.telegram.dev_chat_id' => 'test-only']);
        SubscriptionType::query()->update(['is_active' => false]);
        $type = $this->type('summary-image');
        foreach (['Germany' => 'unhealthy', 'Netherlands' => 'warning', 'Healthy' => 'healthy'] as $group => $status) {
            SubscriptionProfileHealthCheck::query()->create([
                'flow' => 'subscription:'.$type->id, 'profile_key' => hash('sha256', $group),
                'name' => $group, 'group_name' => $group, 'status' => $status, 'checked_at' => now(),
            ]);
        }
        $sections = app(SubscriptionHealthOverview::class)->summarySections(false);
        $this->assertSame(1, $sections[0]['healthy']);
        $this->assertSame(3, $sections[0]['total']);
        $this->assertSame(['Germany', 'Netherlands'], array_column($sections[0]['rows'], 'name'));
        app()->call([new \App\Jobs\SendSubscriptionHealthSummaryJob(includeStaleResults: true), 'handle']);

        Queue::assertPushed(\App\Jobs\SendTelegramPhotoJob::class, function ($job): bool {
            $png = base64_decode($job->base64Contents, true);
            return is_string($png) && str_starts_with($png, "\x89PNG\r\n\x1a\n")
                && $job->caption === 'Состояние подписок';
        });
        Queue::assertNotPushed(\App\Jobs\SendTelegramMessageJob::class);

        $rows = array_map(fn (int $index): array => ['name' => 'Group '.$index, 'status' => 'warning', 'healthy' => 1, 'total' => 2], range(1, 40));
        $images = app(\App\Services\HealthCheckSummaryImageRenderer::class)->render([
            ['name' => 'Large subscription', 'healthy' => 40, 'total' => 80, 'rows' => $rows],
        ], true);
        $this->assertCount(2, $images);
        foreach ($images as $png) {
            $image = new \Imagick();
            $image->readImageBlob($png);
            $this->assertSame('PNG', $image->getImageFormat());
            $this->assertSame(800, $image->getImageWidth());
            $image->destroy();
        }
    }

}
