<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class VlessExternalSubscriptionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'sort_order' => (int) $this->sort_order,
            'group_id' => $this->resource->relationLoaded('configGroups')
                ? $this->resource->configGroups->first()?->id
                : $this->resource->configGroups()->value('config_groups.id'),
            'description' => $this->description,
            'subtitle' => $this->subtitle,
            'type' => $this->type,
            'source_format' => $this->source_format?->value ?? $this->source_format,
            'source_url' => $this->source_url,
            'fetch_server_id' => $this->fetch_server_id,
            'filter_pattern' => $this->filter_pattern,
            'except_pattern' => $this->except_pattern,
            'connect_name_prefix' => $this->connect_name_prefix,
            'geodata_id' => $this->geodata_id === null ? null : (int) $this->geodata_id,
            'geodata_source' => $this->geodata_source->value,
            'include_in_main_subscription' => (bool) $this->include_in_main_subscription,
            'include_in_whitelist' => (bool) $this->include_in_whitelist,
            'include_in_connect_v2' => (bool) $this->include_in_connect_v2,
            'is_free' => (bool) $this->is_free,
            'is_active' => (bool) $this->is_active,
            'is_ready' => (bool) $this->is_ready,
            'health_check_enabled' => (bool) $this->health_check_enabled,
            'last_synced_at' => optional($this->last_synced_at)?->toAtomString(),
            'last_sync_error' => $this->last_sync_error,
            'configs_count' => $this->when(isset($this->configs_count), (int) $this->configs_count),
            'configs' => $this->whenLoaded('configs', fn () => $this->configs->map(fn ($config) => [
                'id' => $config->id,
                'name' => $config->name,
                'protocol' => $config->protocol,
                'url' => $config->url,
                'json' => $config->json,
            ])->values()->all()),
            'links' => [
                'edit' => route('vless-external-subscriptions.edit', $this->resource),
                'sync' => route('vless-external-subscriptions.sync', $this->resource),
            ],
        ];
    }
}
