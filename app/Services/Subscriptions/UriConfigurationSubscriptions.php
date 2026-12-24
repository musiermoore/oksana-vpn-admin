<?php

declare(strict_types=1);

namespace App\Services\Subscriptions;

use App\DTOs\Subscription\NormalizedNode;
use App\Models\SubscriptionTypeItem;
use App\Models\User;
use App\Models\XrayCustomConfig;
use App\Services\ExternalSubscriptions\VlessExternalSubscriptionSyncService;
use Illuminate\Support\Collection;

final class UriConfigurationSubscriptions
{
    /** @param Collection<int, SubscriptionTypeItem> $items
     * @return list<NormalizedNode>
     */
    public function collect(User $user, Collection $items, UserSubscriptionService $subscriptions): array
    {
        $items = $items->where('source_type', SubscriptionTypeItem::SOURCE_XRAY_CUSTOM_CONFIG)->keyBy('source_id');
        if ($items->isEmpty()) {
            return [];
        }

        $configs = XrayCustomConfig::query()->active()->where('output_format', 'uri')
            ->whereIn('id', $items->keys()->all())
            ->when(! $user->hasActiveAccess() || $user->hasDebt(), fn ($query) => $query->where(fn ($query) => $query
                ->where('is_free', true)->orWhereIn('id', $items->where('is_free', true)->keys()->all())))
            ->when(! $user->is_health_check_user, fn ($query) => $query->where(fn ($query) => $query
                ->where('is_public', true)->orWhereHas('userAssignments', fn ($query) => $query->where('user_id', $user->id))))
            ->with('configGroups')->get();

        $nodes = $subscriptions->buildNamedNodes($user, VlessExternalSubscriptionSyncService::PURPOSE_CUSTOM);
        $selector = new ConfigurationSourceSelector;

        return $configs->flatMap(function (XrayCustomConfig $config) use ($nodes, $selector, $items): array {
            $selected = $selector->uriNodes($nodes, $config);

            return array_map(
                fn (NormalizedNode $node, int $index): NormalizedNode => $this->orderedNode($node, $items[$config->id], $index),
                $selected,
                array_keys($selected),
            );
        })->values()->all();
    }

    private function orderedNode(NormalizedNode $node, SubscriptionTypeItem $item, int $index): NormalizedNode
    {
        return new NormalizedNode(
            $node->id, $node->serverName, $item->sort_order, $index, $node->protocol, $node->transport,
            $node->uri, $node->serverId, $node->configId, $node->sourceType, $node->sortServerName,
            [...$node->meta, 'subscription_type_item_id' => $item->getKey() ?? ('profile-'.$item->source_id)],
        );
    }
}
