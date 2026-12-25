<?php

declare(strict_types=1);

namespace App\Services\ExternalSubscriptions;

use App\Models\Server;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class ExternalSubscriptionHttpFetcher
{
    public function __construct(private readonly ExternalSubscriptionSshFetcher $sshFetcher) {}

    public function get(string $url, ?int $serverId = null, bool $followRedirects = true, int $timeout = 20): Response
    {
        $url = ExternalSubscriptionPullHeaders::urlWithHwid($url);
        if ($serverId !== null) {
            $server = Server::query()->find($serverId);
            if ($server === null || (blank($server->ssh_private_key) && blank($server->ssh_password))) {
                throw new ExternalSubscriptionFetchException('Выбранный сервер загрузки недоступен или не имеет SSH-доступа.');
            }

            return $this->sshFetcher->get($server, $url, $followRedirects, $timeout);
        }

        $request = Http::withHeaders(ExternalSubscriptionPullHeaders::HEADERS)->timeout($timeout);
        if (! $followRedirects) {
            $request->withoutRedirecting();
        }

        return $request->get($url);
    }
}
