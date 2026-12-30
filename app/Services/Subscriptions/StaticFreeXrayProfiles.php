<?php

declare(strict_types=1);

namespace App\Services\Subscriptions;

use App\DTOs\Subscription\NormalizedNode;
use App\DTOs\Subscription\SubscriptionBuildResult;
use App\Models\SubscriptionType;
use App\Models\SubscriptionTypeItem;
use App\Models\User;
use App\Models\VlessConfig;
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
        private readonly NormalizedNodeService $localNodes,
    ) {}

    /** @param list<int> $ids */
    public function checkConfigs(array $ids, ?int $assignmentId = null, ?User $source = null): Collection
    {
        if ($ids === []) {
            return collect();
        }

        $configs = XrayCustomConfig::query()->whereIn('id', $ids)
            ->when($assignmentId !== null, fn ($query) => $query->whereHas(
                'userAssignments',
                fn ($assignment) => $assignment->where('user_id', $assignmentId),
            ))
            ->with(['dnsSettings', 'geodata', 'clientGeodata', 'outboundGroups.fallbackGroup', 'siteRoutings', 'configGroups'])
            ->get();

        return $this->checkTargets($configs, $source);
    }

    public function errorMessage(?string $reason): string
    {
        return match ($reason) {
            'format' => 'Профиль имеет формат URI. Для статической Free необходим JSON.',
            'inactive' => 'Профиль Xray выключен. Включите его в настройках профиля.',
            'private' => 'Профиль Xray закрытый. Без токена можно выдавать только публичные профили.',
            'paid' => 'Профиль Xray платный. Отметьте «Бесплатная» в настройках самого профиля.',
            'proxy' => 'В профиле выбраны прокси-узлы. Выберите служебный аккаунт Free с отдельными VPN-ключами для этих узлов.',
            'local' => 'В профиле выбраны локальные узлы. Выберите служебный аккаунт Free с отдельными VPN-ключами для этих узлов.',
            'missing_local' => 'У выбранного аккаунта Free нет действующих VPN-ключей для всех выбранных локальных или прокси-узлов.',
            'empty' => 'В профиле нет внешних узлов. Добавьте бесплатную внешнюю подписку или её узлы.',
            'missing' => 'Один из внешних узлов удалён. Проверьте источники профиля.',
            'external' => 'Одна из внешних подписок платная, выключена или не готова. Проверьте её настройки.',
            default => 'Профиль Xray не найден.',
        };
    }

    /** @param array<int, NormalizedNode> $nodes */
    public function build(SubscriptionType $type, array $nodes, ?string $client): SubscriptionBuildResult
    {
        $items = $type->items->where('source_type', SubscriptionTypeItem::SOURCE_XRAY_CUSTOM_CONFIG)
            ->where('is_enabled', true)->where('is_free', true)->keyBy('source_id');
        $source = $type->free_source_user_id === null ? null : User::query()->freeSourceAccounts()->find($type->free_source_user_id);
        $assignmentId = $type->free_source_user_id === null
            ? User::query()->where('is_health_check_user', true)->value('id')
            : $source?->id;

        if ($assignmentId === null || $items->isEmpty()) {
            return $this->builder->buildForSubscriptionType($nodes, $type->kind);
        }

        // The saved type and enabled item explicitly assign a dedicated Free account; a missing
        // manual pivot must not remove that profile. Legacy health-check delivery still requires its pivot.
        $requiredPivot = $type->exists && $source === null ? (int) $assignmentId : null;
        $entries = $this->checkConfigs($items->keys()->all(), $requiredPivot, $source)
            ->whereNull('reason');
        $externalNodes = collect($this->externalSubscriptions->getNamedNodesForSubscriptionIds(
            null,
            $entries->pluck('subscription_ids')->flatten()->unique()->values()->all(),
            false,
        ));
        $profiles = collect($nodes)->map(fn (NormalizedNode $node): array => [
            'order' => $node->sortGroupOrder,
            'result' => $this->builder->buildForSubscriptionType([$node], $type->kind),
        ]);

        foreach ($entries as $entry) {
            $config = $entry['config'];
            $selectedNodes = $externalNodes->filter(fn (NormalizedNode $node): bool =>
                in_array($node->meta['external_subscription_id'] ?? null, $entry['whole_subscriptions'], true)
                || in_array($node->meta['external_subscription_config_id'] ?? null, $entry['config_ids'], true)
            )->values()->all();

            $selectedNodes = [...$selectedNodes, ...$entry['local_nodes']];

            if ($selectedNodes !== []) {
                $profiles->push([
                    'order' => $items[$config->id]->sort_order,
                    'result' => $this->builder->buildForCustomConfig($selectedNodes, $config, $client, $type->kind),
                ]);
            }
        }

        $profiles = $profiles->sortBy('order');
        $content = $profiles
            // Keep nested JSON objects intact: an empty Xray strategy settings object is not a list.
            ->flatMap(fn (array $entry): array => json_decode($entry['result']->content, associative: false, flags: JSON_THROW_ON_ERROR))
            ->values()->all();

        return new SubscriptionBuildResult(
            content: json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '[]',
            contentType: 'application/json; charset=UTF-8',
            fileExtension: 'json',
            externalSubscriptionIdsByProfile: $profiles->flatMap(fn (array $entry): array => $entry['result']->externalSubscriptionIdsByProfile)->values()->all(),
        );
    }

    private function checkTargets(Collection $configs, ?User $source): Collection
    {
        $targets = $configs->mapWithKeys(fn (XrayCustomConfig $config): array => [$config->id => $this->targets($config)]);
        $ids = $targets->pluck('config_ids')->flatten()->unique()->all();
        $parents = VlessExternalSubscriptionConfig::query()->whereIn('id', $ids)
            ->pluck('vless_external_subscription_id', 'id')->map(fn ($id): int => (int) $id);
        $allowed = VlessExternalSubscription::query()->whereIn('id', $targets->pluck('whole_subscriptions')->flatten()
            ->merge($parents->values())->unique()->all())
            ->where('is_active', true)->where('is_ready', true)->where('is_free', true)
            ->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $localNodes = $source !== null && $targets->contains(fn (array $target): bool => $target['proxy_ids'] !== [] || $target['inbound_ids'] !== [])
            ? $this->collectDedicatedNodes($source) : collect();

        return $configs->mapWithKeys(fn (XrayCustomConfig $config): array => [
            (int) $config->id => $this->checkTarget($config, $targets[$config->id], $parents, $allowed, $source !== null, $localNodes),
        ]);
    }

    private function checkTarget(
        XrayCustomConfig $config,
        array $target,
        Collection $parents,
        array $allowed,
        bool $hasDedicatedAccount,
        Collection $localNodes,
    ): array {
        $individual = $parents->only($target['config_ids']);
        $sources = array_values(array_unique([...$target['whole_subscriptions'], ...$individual->values()->all()]));
        $chosenLocal = $this->selectDedicatedNodes($localNodes, $target);
        $reason = $this->targetError($config, $target, $sources, $individual->count(), $allowed, $hasDedicatedAccount, $chosenLocal);

        return ['config' => $config, 'subscription_ids' => $sources, 'reason' => $reason, 'local_nodes' => $chosenLocal->all(), ...$target];
    }

    private function targetError(
        XrayCustomConfig $config,
        array $target,
        array $sources,
        int $individualCount,
        array $allowed,
        bool $hasDedicatedAccount,
        Collection $chosenLocal,
    ): ?string {
        return match (true) {
            $config->output_format !== 'json' => 'format',
            ! $config->is_active => 'inactive',
            ! $config->is_public => 'private',
            ! $config->is_free => 'paid',
            ! $hasDedicatedAccount && $target['proxy_ids'] !== [] => 'proxy',
            ! $hasDedicatedAccount && $target['inbound_ids'] !== [] => 'local',
            array_diff($target['proxy_ids'], $chosenLocal->pluck('meta.proxy_id')->all()) !== [],
            array_diff($target['inbound_ids'], $chosenLocal->pluck('meta.xray_inbound_id')->all()) !== [] => 'missing_local',
            $individualCount !== count($target['config_ids']) => 'missing',
            $sources === [] && $chosenLocal->isEmpty() => 'empty',
            array_diff($sources, $allowed) !== [] => 'external',
            default => null,
        };
    }

    /** @return Collection<int, NormalizedNode> */
    private function collectDedicatedNodes(User $source): Collection
    {
        $nodes = collect($this->localNodes->collect($source, null));
        $probes = VlessConfig::query()->whereIn('vless_configs.id', $nodes->pluck('configId')->unique()->all())
            ->join('xray_inbound_health_checks as health', function ($join): void {
                $join->on('health.probe_client_id', '=', 'vless_configs.uuid')
                    ->orOn('health.probe_client_email', '=', 'vless_configs.name');
            })->pluck('vless_configs.id')->map(fn ($id): int => (int) $id)->all();

        return $nodes->reject(fn (NormalizedNode $node): bool => in_array($node->configId, $probes, true));
    }

    private function selectDedicatedNodes(Collection $nodes, array $target): Collection
    {
        return $nodes->filter(fn (NormalizedNode $node): bool => isset($node->meta['proxy_id'])
            ? in_array($node->meta['proxy_id'], $target['proxy_ids'], true)
            : in_array($node->meta['xray_inbound_id'] ?? null, $target['inbound_ids'], true)
        )->map(fn (NormalizedNode $node): NormalizedNode => $this->scopeProxyNode($node))->values();
    }

    private function scopeProxyNode(NormalizedNode $node): NormalizedNode
    {
        if (! isset($node->meta['proxy_id'])) {
            return $node;
        }

        // Do not match a proxy indirectly by its inbound when rendering another outbound group.
        $meta = $node->meta;
        unset($meta['xray_inbound_id']);

        return new NormalizedNode(
            $node->id, $node->serverName, $node->sortGroupOrder, $node->sortItemOrder,
            $node->protocol, $node->transport, $node->uri, $node->serverId,
            $node->configId, $node->sourceType, $node->sortServerName, $meta,
        );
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
            'inbound_ids' => $ids('xray_inbound_ids'),
            'proxy_ids' => $ids('proxy_ids'),
        ];
    }
}
