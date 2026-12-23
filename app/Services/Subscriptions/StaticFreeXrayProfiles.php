<?php

declare(strict_types=1);

namespace App\Services\Subscriptions;

use App\DTOs\Subscription\NormalizedNode;
use App\DTOs\Subscription\SubscriptionBuildResult;
use App\Models\SubscriptionType;
use App\Models\SubscriptionTypeItem;
use App\Models\User;
use App\Models\VlessExternalSubscription;
use App\Models\VlessExternalSubscriptionConfig;
use App\Models\XrayCustomConfig;
use App\Services\ExternalSubscriptions\VlessExternalSubscriptionAccessService;
use App\Services\Subscriptions\Builders\ConnectJsonBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

final class StaticFreeXrayProfiles
{
    public function __construct(
        private readonly VlessExternalSubscriptionAccessService $externalSubscriptions,
        private readonly ConnectJsonBuilder $builder,
    ) {}

    /** @param list<int> $ids
     *  @return Collection<int, array{config:XrayCustomConfig,subscription_ids:list<int>,whole_subscriptions:list<int>,config_ids:list<int>,local:bool}>
     */
    public function eligibleConfigs(array $ids, ?int $assignmentId = null): Collection
    {
        if ($ids === []) {
            return collect();
        }

        $configs = XrayCustomConfig::query()->whereIn('id', $ids)
            ->where('is_active', true)->where('is_public', true)->where('is_free', true)
            ->when($assignmentId !== null, fn ($query) => $query->whereHas(
                'userAssignments',
                fn ($assignment) => $assignment->where('user_id', $assignmentId),
            ))
            ->with(['dnsSettings', 'geodata', 'clientGeodata', 'outboundGroups.fallbackGroup', 'siteRoutings', 'configGroups'])
            ->get();

        return $this->withAllowedTargets($configs);
    }

    /** @param array<int, NormalizedNode> $nodes */
    public function build(SubscriptionType $type, array $nodes, ?string $client): SubscriptionBuildResult
    {
        $items = $type->items->where('source_type', SubscriptionTypeItem::SOURCE_XRAY_CUSTOM_CONFIG)
            ->where('is_enabled', true)->where('is_free', true)->keyBy('source_id');
        $healthId = $items->isEmpty() ? null : User::query()->where('is_health_check_user', true)->value('id');

        if ($healthId === null) {
            return $this->builder->buildForSubscriptionType($nodes, $type->kind);
        }

        // Draft preview is authenticated and may simulate the assignment made by a successful save.
        $entries = $this->eligibleConfigs($items->keys()->all(), $type->exists ? (int) $healthId : null);
        $externalNodes = collect($this->externalSubscriptions->getNamedNodesForSubscriptionIds(
            null,
            $entries->pluck('subscription_ids')->flatten()->unique()->values()->all(),
            false,
        ));
        $profiles = collect($nodes)->map(fn (NormalizedNode $node): array => [
            'order' => $node->sortGroupOrder,
            'json' => $this->builder->buildForSubscriptionType([$node], $type->kind)->content,
        ]);

        foreach ($entries as $entry) {
            $config = $entry['config'];
            $selectedNodes = $externalNodes->filter(fn (NormalizedNode $node): bool =>
                in_array($node->meta['external_subscription_id'] ?? null, $entry['whole_subscriptions'], true)
                || in_array($node->meta['external_subscription_config_id'] ?? null, $entry['config_ids'], true)
            )->values()->all();

            if ($selectedNodes !== []) {
                $profiles->push([
                    'order' => $items[$config->id]->sort_order,
                    'json' => $this->builder->buildForCustomConfig($selectedNodes, $config, $client, $type->kind)->content,
                ]);
            }
        }

        $content = $profiles->sortBy('order')
            ->flatMap(fn (array $entry): array => json_decode($entry['json'], true, flags: JSON_THROW_ON_ERROR))
            ->values()->all();

        return new SubscriptionBuildResult(
            content: json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '[]',
            contentType: 'application/json; charset=UTF-8',
            fileExtension: 'json',
        );
    }

    private function withAllowedTargets(Collection $configs): Collection
    {
        $targets = $configs->mapWithKeys(fn (XrayCustomConfig $config): array => [$config->id => $this->targets($config)]);
        $ids = $targets->pluck('config_ids')->flatten()->unique()->all();
        $parents = VlessExternalSubscriptionConfig::query()->whereIn('id', $ids)
            ->pluck('vless_external_subscription_id', 'id')->map(fn ($id): int => (int) $id);
        $allowed = VlessExternalSubscription::query()->whereIn('id', $targets->pluck('whole_subscriptions')->flatten()
            ->merge($parents->values())->unique()->all())
            ->where('is_active', true)->where('is_ready', true)->where('is_free', true)
            ->pluck('id')->map(fn ($id): int => (int) $id)->all();

        return $configs->map(function (XrayCustomConfig $config) use ($targets, $parents, $allowed): ?array {
            $target = $targets[$config->id];
            $individual = $parents->only($target['config_ids']);
            $sources = array_values(array_unique([...$target['whole_subscriptions'], ...$individual->values()->all()]));

            if ($target['local'] || $sources === [] || $individual->count() !== count($target['config_ids'])
                || array_diff($sources, $allowed) !== []) {
                return null;
            }

            return ['config' => $config, 'subscription_ids' => $sources, ...$target];
        })->filter()->keyBy(fn (array $entry): int => (int) $entry['config']->id);
    }

    private function targets(XrayCustomConfig $config): array
    {
        $scopes = $config->outboundGroups->isNotEmpty()
            ? $config->outboundGroups->where('is_active', true)
            : collect([$config]);

        $ids = fn (string $field): array => $scopes->flatMap(fn (Model $scope): array => $scope->{$field} ?? [])
            ->map(fn ($id): int => (int) $id)->unique()->values()->all();

        return [
            'whole_subscriptions' => $ids('external_subscription_ids'),
            'config_ids' => $ids('external_subscription_config_ids'),
            'local' => $ids('xray_inbound_ids') !== [] || $ids('proxy_ids') !== [],
        ];
    }
}
