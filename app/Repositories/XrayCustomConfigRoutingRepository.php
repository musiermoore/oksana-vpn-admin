<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\XrayCustomConfig;
use App\Models\XrayRouting;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Pivot;

class XrayCustomConfigRoutingRepository
{
    /** @param list<int> $ids */
    public function sync(XrayCustomConfig $config, array $ids): void
    {
        $config->siteRoutings()->sync($this->orderedLinks($config, $ids));
    }

    public function copy(XrayCustomConfig $source, XrayCustomConfig $copy): void
    {
        $copy->siteRoutings()->attach($this->orderedLinks($source, $source->siteRoutings->modelKeys()));
    }

    /** @param list<int> $ids */
    public function forDraft(XrayCustomConfig $draft, ?XrayCustomConfig $saved, array $ids): Collection
    {
        $links = $this->orderedLinks($saved, $ids);
        $routings = XrayRouting::query()->whereKey($ids)->get()->keyBy('id');

        return new Collection(array_values(array_filter(array_map(function (int $id) use ($draft, $links, $routings): ?XrayRouting {
            $routing = $routings->get($id);
            $routing?->setRelation('pivot', Pivot::fromAttributes($draft, $links[$id], 'xray_custom_config_routing'));

            return $routing;
        }, $ids))));
    }

    /** @param list<int> $ids */
    private function orderedLinks(?XrayCustomConfig $config, array $ids): array
    {
        $previous = $config?->siteRoutings->keyBy('id');
        $links = [];
        foreach ($ids as $index => $id) {
            $links[$id] = [
                'sort_order' => $index,
                'mode' => $previous?->get($id)?->pivot->mode ?? XrayCustomConfig::ROUTING_EXPLICIT,
            ];
        }

        return $links;
    }
}
