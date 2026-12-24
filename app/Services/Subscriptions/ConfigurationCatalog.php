<?php

declare(strict_types=1);

namespace App\Services\Subscriptions;

use App\Models\Proxy;
use App\Models\VlessExternalSubscription;
use App\Models\XrayInbound;

final class ConfigurationCatalog
{
    /** @return list<array<string, mixed>> */
    public function sources(): array
    {
        $inbounds = XrayInbound::query()->with('server:id,name,is_active')->ordered()->get();
        $proxies = Proxy::query()->with('server:id,name')->orderBy('sort_order')->get();
        $subscriptions = VlessExternalSubscription::query()->withCount('configs')->ordered()->get();

        return [
            ...$inbounds->map(fn (XrayInbound $inbound): array => [
                'type' => 'inbound',
                'id' => $inbound->id,
                'name' => ($inbound->server?->name ?? 'Сервер').' · '.(data_get($inbound->params, 'remark') ?: 'Инбаунд #'.$inbound->external_id),
                'detail' => data_get($inbound->params, 'protocol', ''),
                'active' => $inbound->is_active && $inbound->server?->is_active,
                'settings_url' => route('inbound-settings.edit', $inbound),
                'create_url' => route('xray-custom-configs.create', ['type' => 'inbound', 'source' => $inbound->id]),
            ])->all(),
            ...$proxies->map(fn (Proxy $proxy): array => [
                'type' => 'proxy',
                'id' => $proxy->id,
                'name' => $proxy->name,
                'detail' => $proxy->server?->name,
                'active' => $proxy->is_ready,
                'settings_url' => route('proxies.edit', $proxy),
                'create_url' => route('xray-custom-configs.create', ['type' => 'proxy', 'source' => $proxy->id]),
            ])->all(),
            ...$subscriptions->map(fn (VlessExternalSubscription $source): array => [
                'type' => 'external_subscription',
                'id' => $source->id,
                'name' => $source->name,
                'detail' => $source->configs_count.' узлов',
                'active' => $source->is_active && $source->is_ready,
                'settings_url' => route('vless-external-subscriptions.edit', $source),
                'create_url' => route('xray-custom-configs.create', ['type' => 'external_subscription', 'source' => $source->id]),
            ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function prefill(string $type, int $id): array
    {
        $field = match ($type) {
            'inbound' => 'xray_inbound_ids',
            'proxy' => 'proxy_ids',
            'external_subscription' => 'external_subscription_ids',
            default => null,
        };
        $source = collect($this->sources())->first(fn (array $source): bool => $source['type'] === $type && $source['id'] === $id);

        return $field !== null && $source !== null
            ? ['configuration_type' => $type, $field => [$id], 'name' => $source['name'], 'slug' => str_replace('_', '-', $type).'-'.$id]
            : [];
    }
}
