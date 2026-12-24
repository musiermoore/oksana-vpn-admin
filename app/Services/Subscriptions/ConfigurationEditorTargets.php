<?php

declare(strict_types=1);

namespace App\Services\Subscriptions;

use App\Models\Proxy;
use App\Models\Server;
use App\Models\VlessExternalSubscription;
use App\Models\VlessExternalSubscriptionConfig;
use App\Models\XrayInbound;

final class ConfigurationEditorTargets
{
    /** @return array<string, mixed> */
    public function get(): array
    {
        $servers = Server::query()->whereHas('xrayInbounds')
            ->with(['xrayInbounds' => fn ($query) => $query->select('id', 'server_id', 'external_id', 'params', 'is_active', 'is_public')])
            ->ordered()->get();

        return [
            'servers' => $servers->map(fn (Server $server): array => [
                'id' => $server->id,
                'name' => $server->name,
                'xray_inbounds' => $server->xrayInbounds->map(fn (XrayInbound $inbound): array => $this->inbound($inbound, $server))->values()->all(),
            ])->values()->all(),
            'external_subscriptions' => VlessExternalSubscription::query()
                ->with('configs:id,vless_external_subscription_id,name,protocol,url,json')
                ->ordered()->get(['id', 'name', 'is_active', 'is_ready'])
                ->map(fn (VlessExternalSubscription $source): array => $this->external($source))->all(),
            'proxies' => Proxy::query()
                ->with('server:id,name,is_active', 'xrayInbound:id,server_id,params,is_active,is_public')
                ->orderBy('server_id')->orderBy('sort_order')->get()
                ->map(fn (Proxy $proxy): array => $this->proxy($proxy, $servers->firstWhere('id', $proxy->server_id)))->all(),
        ];
    }

    private function inbound(XrayInbound $inbound, Server $server): array
    {
        $protocol = ConfigurationProtocol::normalize((string) data_get($inbound->params, 'protocol', ''));

        return [
            'id' => $inbound->id,
            'external_id' => $inbound->external_id,
            'protocol' => $protocol,
            'protocols' => array_values(array_filter([$protocol])),
            'connection_labels' => ConfigurationConnectionLabels::forInbound($inbound),
            'remark' => (string) data_get($inbound->params, 'remark', ''),
            'active' => $inbound->is_active && $server->is_active,
        ];
    }

    private function proxy(Proxy $proxy, ?Server $server): array
    {
        $inbounds = $proxy->xray_inbound_id !== null
            ? collect([$proxy->xrayInbound])->filter()
            : ($server?->xrayInbounds ?? collect());
        $protocols = $inbounds->map(fn (XrayInbound $inbound): string => ConfigurationProtocol::normalize((string) data_get($inbound->params, 'protocol', '')))
            ->filter()->unique()->values()->all();

        return [
            'id' => $proxy->id,
            'name' => $proxy->name,
            'server' => $proxy->server ? ['id' => $proxy->server->id, 'name' => $proxy->server->name] : null,
            'is_ready' => $proxy->is_ready,
            'protocols' => $protocols,
            'connection_labels' => ConfigurationConnectionLabels::forInbounds($inbounds),
        ];
    }

    private function external(VlessExternalSubscription $source): array
    {
        $configs = $source->configs->map(fn (VlessExternalSubscriptionConfig $config): array => [
            'id' => $config->id,
            'name' => $config->name,
            'protocols' => is_array($config->json)
                ? ConfigurationProtocol::forJsonProfile($config->json)
                : array_values(array_filter([ConfigurationProtocol::normalize((string) $config->protocol)])),
            'uri_protocols' => array_values(array_filter([ConfigurationProtocol::normalize((string) $config->protocol)])),
            ...ConfigurationConnectionLabels::forExternalConfig($config),
        ])->values();

        return [
            'id' => $source->id,
            'name' => $source->name,
            'active' => $source->is_active && $source->is_ready,
            'configs' => $configs->all(),
            'protocols' => $configs->pluck('protocols')->flatten()->unique()->values()->all(),
            'uri_protocols' => $configs->pluck('uri_protocols')->flatten()->unique()->values()->all(),
            'connection_labels' => $configs->pluck('connection_labels')->flatten()->unique()->values()->all(),
            'uri_connection_labels' => $configs->pluck('uri_connection_labels')->flatten()->unique()->values()->all(),
        ];
    }
}
