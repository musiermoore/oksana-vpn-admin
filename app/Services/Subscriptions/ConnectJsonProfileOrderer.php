<?php

declare(strict_types=1);

namespace App\Services\Subscriptions;

use App\DTOs\Subscription\NormalizedNode;
use App\DTOs\Subscription\SubscriptionBuildResult;
use App\Models\User;
use App\Models\XrayCustomConfig;
use App\Models\XrayRouting;
use App\Services\Subscriptions\Builders\ConnectJsonBuilder;

final class ConnectJsonProfileOrderer
{
    /**
     * @param  array<int, NormalizedNode>  $nodes
     * @param  array<int, NormalizedNode>  $customNodes
     */
    public function build(
        ConnectJsonBuilder $builder,
        array $nodes,
        array $customNodes,
        User $user,
        ?string $client = null,
        string $subscriptionType = XrayRouting::SUBSCRIPTION_CONNECT,
        ?array $customConfigIds = null,
        ?array $customConfigSortOrderById = null,
        bool $includePaidCustomConfigs = true,
        array $freeCustomConfigIds = [],
        bool $includeConfigGroup = false,
    ): SubscriptionBuildResult {
        $customConfigs = XrayCustomConfig::query()
            ->active()
            ->where('output_format', 'json')
            ->when($customConfigIds === null, fn ($query) => $query->where('configuration_type', 'custom')->where('include_in_legacy', true))
            ->when($customConfigIds !== null, fn ($query) => $query->whereIn('id', $customConfigIds))
            ->when(! $includePaidCustomConfigs, fn ($query) => $query->where(fn ($query) => $query
                ->where('is_free', true)
                ->orWhereIn('id', $freeCustomConfigIds)))
            ->when(! $user->is_health_check_user, fn ($query) => $query->where(function ($configQuery) use ($user): void {
                $configQuery->where('is_public', true)
                    ->orWhereHas('userAssignments', fn ($assignmentQuery) => $assignmentQuery->where('user_id', $user->id));
            }))
            ->where(fn ($query) => $query->whereDoesntHave('geodataTestGrant')
                ->orWhere(fn ($private) => $private->where('is_public', false)->where('is_free', false)
                    ->where('include_in_legacy', false)
                    ->whereHas('userAssignments', fn ($assignments) => $assignments->where('user_id', $user->id))
                    ->whereDoesntHave('userAssignments', fn ($assignments) => $assignments->where('user_id', '!=', $user->id))
                    ->whereHas('geodataTestGrant', fn ($grant) => $grant->where('user_id', $user->id)->where('expires_at', '>', now()))))
            ->ordered()
            ->with(['dnsSettings', 'geodata', 'clientGeodata', 'outboundGroups.fallbackGroup', 'siteRoutings', 'configGroups'])
            ->get();

        $entries = collect($this->buildBaseProfileEntries($builder, $nodes, $subscriptionType, $includeConfigGroup))
            ->merge($customConfigs->map(function (XrayCustomConfig $config) use ($builder, $customNodes, $client, $subscriptionType, $includeConfigGroup, $customConfigSortOrderById): array {
                $result = $builder->buildForCustomConfig($customNodes, $config, $client, $subscriptionType, $includeConfigGroup);

                return [
                    'type' => 'xray_custom_config',
                    'id' => (int) $config->id,
                    'sort_order' => (int) ($customConfigSortOrderById[$config->id] ?? $config->sort_order),
                    'profiles' => json_decode($result->content),
                    'source_ids' => $result->externalSubscriptionIdsByProfile,
                ];
            }))
            ->filter(fn (array $entry): bool => is_array($entry['profiles']))
            ->sort(fn (array $left, array $right): int => [
                $left['sort_order'],
                $left['type'],
                $left['id'],
            ] <=> [
                $right['sort_order'],
                $right['type'],
                $right['id'],
            ]);

        $profiles = $entries
            ->flatMap(fn (array $entry): array => $entry['profiles'])
            ->values()
            ->all();

        return new SubscriptionBuildResult(
            content: json_encode($profiles, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '[]',
            contentType: 'application/json; charset=UTF-8',
            fileExtension: 'json',
            externalSubscriptionIdsByProfile: $entries->flatMap(fn (array $entry): array => $entry['source_ids'])->values()->all(),
        );
    }

    /**
     * @param  array<int, NormalizedNode>  $nodes
     * @return array<int, array{type:string,id:int,sort_order:int,profiles:array<int,mixed>}>
     */
    private function buildBaseProfileEntries(
        ConnectJsonBuilder $builder,
        array $nodes,
        string $subscriptionType,
        bool $includeConfigGroup,
    ): array
    {
        return collect($nodes)
            ->groupBy(fn (NormalizedNode $node): string => isset($node->meta['subscription_type_item_id'])
                ? 'subscription_type_item:'.(int) $node->meta['subscription_type_item_id']
                : ($node->sourceType === 'external_subscription'
                    ? 'external_subscription:'.(int) ($node->meta['external_subscription_id'] ?? 0)
                    : 'server:'.$node->serverId))
            ->map(function ($group) use ($builder, $subscriptionType, $includeConfigGroup): array {
                $node = $group->first();
                $result = $builder->buildForSubscriptionType($group->all(), $subscriptionType, $includeConfigGroup);
                $profiles = json_decode($result->content);

                return [
                    'type' => $node->sourceType === 'external_subscription' ? 'external_subscription' : 'server',
                    'id' => $node->sourceType === 'external_subscription'
                        ? (int) ($node->meta['external_subscription_id'] ?? 0)
                        : $node->serverId,
                    'sort_order' => $node->sortGroupOrder,
                    'profiles' => is_array($profiles) ? $profiles : [],
                    'source_ids' => $result->externalSubscriptionIdsByProfile,
                ];
            })
            ->values()
            ->all();
    }
}
