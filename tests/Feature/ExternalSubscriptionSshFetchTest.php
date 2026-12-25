<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Server;
use App\Models\User;
use App\Models\VlessExternalSubscription;
use App\Services\ExternalSubscriptions\ExternalSubscriptionFetchException;
use App\Services\ExternalSubscriptions\ExternalSubscriptionPullHeaders;
use App\Services\ExternalSubscriptions\ExternalSubscriptionSshFetcher;
use App\Services\ExternalSubscriptions\Incy\IncyCryptLinkEncoder;
use App\Services\ExternalSubscriptions\VlessExternalSubscriptionSyncService;
use App\Services\ServerConsole\ServerSshConnection;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Mockery;
use phpseclib4\Net\SSH2;
use Tests\TestCase;

final class ExternalSubscriptionSshFetchTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://feed.example.test/list';

    private function server(): Server
    {
        return Server::query()->create(['name' => 'Fetch server', 'code' => 'FETCH', 'type' => Server::TYPE_VLESS, 'ip' => '192.0.2.1', 'ssh_username' => 'root', 'ssh_password' => 'fixture-password']);
    }

    private function payload(int $id, array $overrides = []): array
    {
        return array_replace([
            'name' => 'SSH source', 'type' => 'subscription', 'source_format' => 'direct',
            'source_url' => self::URL, 'fetch_server_id' => $id,
            'geodata_source' => 'source', 'include_in_main_subscription' => false,
            'include_in_whitelist' => false, 'include_in_connect_v2' => false,
            'is_free' => false, 'is_active' => true, 'is_ready' => true,
        ], $overrides);
    }

    public function test_preview_and_saved_sync_use_selected_server_without_direct_fallback(): void
    {
        $server = $this->server();
        Http::preventStrayRequests();
        $ssh = Mockery::mock(ExternalSubscriptionSshFetcher::class);
        $url = ExternalSubscriptionPullHeaders::urlWithHwid(self::URL);
        $ssh->shouldReceive('get')->twice()->with(Mockery::on(fn (Server $s) => $s->id === $server->id), $url, true, 20)
            ->andReturn(new Response(new PsrResponse(200, [], 'vless://uuid@de.example.test:443#Germany')));
        $this->app->instance(ExternalSubscriptionSshFetcher::class, $ssh);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->getJson(route('vless-external-subscriptions.create'))->assertOk()
            ->assertJsonFragment(['value' => $server->id, 'label' => 'Fetch server'])->assertDontSee('fixture-password');
        $this->postJson(route('vless-external-subscriptions.preview'), $this->payload($server->id))
            ->assertOk()->assertJsonPath('full.0.name', 'Germany');
        $id = $this->postJson(route('vless-external-subscriptions.store'), $this->payload($server->id))
            ->assertCreated()->json('id');
        $source = VlessExternalSubscription::findOrFail($id);
        $this->assertSame($server->id, $source->fetch_server_id);
        $this->assertSame('Germany', $source->configs()->sole()->name);
        $this->assertDatabaseHas('vless_external_subscriptions', ['id' => $id, 'fetch_server_id' => $server->id]);
        Http::assertNothingSent();
    }

    public function test_incy_redirect_and_final_fetch_use_same_selected_ssh_server(): void
    {
        $server = $this->server();
        config()->set('incy.keymat.remote_enabled', false);
        Http::preventStrayRequests();
        $link = app(IncyCryptLinkEncoder::class)->encode(self::URL);
        $redirect = 'https://redirect.example.test/source';
        $ssh = Mockery::mock(ExternalSubscriptionSshFetcher::class);
        $ssh->shouldReceive('get')->once()->with(Mockery::on(fn (Server $s) => $s->id === $server->id), ExternalSubscriptionPullHeaders::urlWithHwid($redirect), false, Mockery::type('int'))
            ->andReturn(new Response(new PsrResponse(302, ['Location' => $link])));
        $ssh->shouldReceive('get')->once()->with(Mockery::on(fn (Server $s) => $s->id === $server->id), ExternalSubscriptionPullHeaders::urlWithHwid(self::URL), true, 20)
            ->andReturn(new Response(new PsrResponse(200, [], 'trojan://uuid@de.example.test:443#Germany')));
        $this->app->instance(ExternalSubscriptionSshFetcher::class, $ssh);
        $result = app(VlessExternalSubscriptionSyncService::class)->preview($this->payload($server->id, ['source_format' => 'incy', 'source_url' => $redirect]));
        $this->assertSame('Germany', $result['filtered'][0]['name']);
        Http::assertNothingSent();
    }

    public function test_remote_errors_keep_existing_configs_and_are_not_retried_directly(): void
    {
        $server = $this->server();
        Http::preventStrayRequests();
        $ssh = Mockery::mock(ExternalSubscriptionSshFetcher::class);
        $ssh->shouldReceive('get')->once()->andReturn(new Response(new PsrResponse(200, [], 'vless://uuid@de.example.test:443#Germany')));
        $ssh->shouldReceive('get')->twice()->andThrow(new ExternalSubscriptionFetchException('SSH unavailable'));
        $this->app->instance(ExternalSubscriptionSshFetcher::class, $ssh);
        $source = VlessExternalSubscription::create($this->payload($server->id));
        $service = app(VlessExternalSubscriptionSyncService::class);
        $service->sync($source);
        $this->actingAs(User::factory()->create(['is_admin' => true]))->postJson(route('vless-external-subscriptions.preview'), $this->payload($server->id))
            ->assertUnprocessable()->assertJsonPath('message', 'SSH unavailable');
        try {
            $service->sync($source);
            $this->fail('SSH failure must not clear previous configs.');
        } catch (ExternalSubscriptionFetchException) {
            $this->assertSame('Germany', $source->configs()->sole()->name);
        }
        Http::assertNothingSent();
    }

    public function test_ssh_command_pins_public_ip_quotes_arguments_and_returns_http_response(): void
    {
        $server = $this->server();
        $connection = Mockery::mock(ServerSshConnection::class);
        $session = Mockery::mock(SSH2::class);
        $connection->shouldReceive('connect')->once()->andReturn($session);
        $session->shouldReceive('disablePTY')->once();
        $session->shouldReceive('enableQuietMode')->once();
        $session->shouldReceive('setTimeout')->twice();
        $session->shouldReceive('isTimeout')->twice()->andReturn(false);
        $session->shouldReceive('getExitStatus')->twice()->andReturn(0);
        $session->shouldReceive('disconnect')->once();
        $session->shouldReceive('exec')->once()->with("'getent' 'ahosts' 'feed.example.test'", Mockery::type('Closure'))
            ->andReturnUsing(function ($command, $callback) { $callback("93.184.215.14 STREAM feed.example.test\n"); return null; });
        $url = self::URL.'?token=a%27%3Btest&hwid=fixture';
        $session->shouldReceive('exec')->once()->with(Mockery::on(fn (string $command): bool => str_contains($command, "'--resolve' 'feed.example.test:443:93.184.215.14'")
            && str_contains($command, "'--url' '".$url."'") && str_contains($command, "'--proto' '=https'")
            && str_contains($command, "'x-client: INCY'") && str_contains($command, "'Accept-Encoding: gzip, deflate, br'")), Mockery::type('Closure'))
            ->andReturnUsing(function ($command, $callback) { $callback("HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n\r\n[]"); return null; });
        $response = (new ExternalSubscriptionSshFetcher($connection))->get($server, $url);
        $this->assertSame(200, $response->status());
        $this->assertSame('[]', $response->body());
    }

    public function test_ssh_fetch_refuses_private_resolved_address_before_curl_execution(): void
    {
        $server = $this->server();
        $connection = Mockery::mock(ServerSshConnection::class);
        $session = Mockery::mock(SSH2::class);
        $connection->shouldReceive('connect')->once()->andReturn($session);
        $session->shouldReceive('disablePTY')->once();
        $session->shouldReceive('enableQuietMode')->once();
        $session->shouldReceive('setTimeout')->once();
        $session->shouldReceive('exec')->once()->with("'getent' 'ahosts' 'feed.example.test'", Mockery::type('Closure'))
            ->andReturnUsing(function ($command, $callback) { $callback("127.0.0.1 STREAM feed.example.test\n"); return null; });
        $session->shouldReceive('isTimeout')->once()->andReturn(false);
        $session->shouldReceive('getExitStatus')->once()->andReturn(0);
        $session->shouldReceive('disconnect')->once();
        $this->expectException(ExternalSubscriptionFetchException::class);
        $this->expectExceptionMessage('только с публичных IP-адресов');
        (new ExternalSubscriptionSshFetcher($connection))->get($server, self::URL);
    }
}
