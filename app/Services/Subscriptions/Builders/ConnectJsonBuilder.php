<?php

declare(strict_types=1);

namespace App\Services\Subscriptions\Builders;

use App\DTOs\Subscription\NormalizedNode;
use App\DTOs\Subscription\SubscriptionBuildResult;
use App\Models\XrayCustomConfig;
use App\Models\XrayCustomConfigOutboundGroup;
use App\Models\XrayRouting;
use App\Models\XrayRoutingGeodata;
use App\Services\Subscriptions\ConnectJsonProfileSettingsProvider;
use App\Services\Subscriptions\ConfigurationSourceSelector;
use App\Services\Subscriptions\ConfigurationProtocol;
use App\Services\Subscriptions\XrayGeodataAssetService;
use App\Services\Subscriptions\SubscriptionUriParser;
use App\Services\Subscriptions\XrayJsonProfileNormalizer;
use Illuminate\Support\Collection;

class ConnectJsonBuilder implements SubscriptionBuilder
{
    public function __construct(
        private readonly SubscriptionUriParser $parser,
        private readonly ConnectJsonProfileSettingsProvider $settingsProvider,
        private readonly XrayJsonProfileNormalizer $profileNormalizer,
        private readonly XrayGeodataAssetService $geodataAssets,
        private readonly XrayCustomRoutingBuilder $customRoutingBuilder,
    ) {}

    /**
     * @param  array<int, NormalizedNode>  $nodes
     */
    public function build(array $nodes): SubscriptionBuildResult
    {
        return $this->buildForSubscriptionType($nodes, XrayRouting::SUBSCRIPTION_CONNECT);
    }

    /**
     * @param  array<int, NormalizedNode>  $nodes
     */
    public function buildForSubscriptionType(
        array $nodes,
        string $subscriptionType,
        bool $includeConfigGroup = false,
    ): SubscriptionBuildResult {
        $profiles = collect($nodes)
            ->map(function (NormalizedNode $node) use ($subscriptionType, $includeConfigGroup): ?array {
                $profile = $this->buildProfile(
                    $node,
                    $this->routingTypeForNode($node, $subscriptionType),
                    includeConfigGroup: $includeConfigGroup || in_array($subscriptionType, [
                        XrayRouting::SUBSCRIPTION_CONNECT_V2,
                        XrayRouting::SUBSCRIPTION_CONNECT_FREE,
                    ], true),
                );

                if ($profile === null) {
                    return null;
                }

                $profile = $this->profileNormalizer->normalizeProfile($profile);

                return $node->sourceType === 'external_subscription'
                    ? $this->replaceExternalDirectGeodata($profile)
                    : $profile;
            })
            ->filter()
            ->values()
            ->all();

        return new SubscriptionBuildResult(
            content: json_encode($profiles, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '[]',
            contentType: 'application/json; charset=UTF-8',
            fileExtension: 'json',
        );
    }

    /**
     * @param  array<int, NormalizedNode>  $nodes
     */
    public function buildForCustomConfig(
        array $nodes,
        XrayCustomConfig $customConfig,
        ?string $client = null,
        string $subscriptionType = XrayRouting::SUBSCRIPTION_CONNECT,
        bool $includeConfigGroup = false,
    ): SubscriptionBuildResult
    {
        $selector = new ConfigurationSourceSelector;
        if ($customConfig->configuration_type !== 'custom') {
            $selected = $selector->select($nodes, $customConfig);
            $nodes = array_map(fn (NormalizedNode $node): NormalizedNode => $selector->withProfileMetadata($node, $customConfig, count($selected) > 1), $selected);
        }
        $nodes = $selector->filterProtocols($nodes, $customConfig);
        $combined = $customConfig->configuration_type === 'external_subscription' && $customConfig->external_mode === 'combined';
        $groups = $customConfig->relationLoaded('outboundGroups') ? $customConfig->outboundGroups : collect();
        if (! $combined && $customConfig->configuration_type === 'external_subscription' && $groups->isNotEmpty()) {
            return new SubscriptionBuildResult('[]', 'application/json; charset=UTF-8', 'json',
                ['Группы балансировки доступны только при объединении подписки.']);
        }

        if ($combined || $groups->isNotEmpty()) {
            $autoGroup = $combined && $groups->isEmpty();
            if ($autoGroup) {
                $groups = collect([$this->externalPool($customConfig)]);
            }

            return $this->buildGroupedCustomConfig($nodes, $customConfig, $client, $subscriptionType, $includeConfigGroup, $groups, $autoGroup);
        }

        $nodes = $this->filterNodesForTargets(
            $nodes,
            $customConfig->xray_inbound_ids,
            $customConfig->external_subscription_config_ids,
            $customConfig->external_subscription_ids,
            $customConfig->proxy_ids,
        );

        $profiles = collect($nodes)
            ->map(fn (NormalizedNode $node) => $this->buildProfile(
                $node,
                $this->routingTypeForNode($node, $subscriptionType),
                $customConfig,
                $client,
                $includeConfigGroup || in_array($subscriptionType, [
                    XrayRouting::SUBSCRIPTION_CONNECT_V2,
                    XrayRouting::SUBSCRIPTION_CONNECT_FREE,
                ], true),
            ))
            ->filter()
            ->map(fn (array $profile): array => $this->profileNormalizer->normalizeProfile($profile, $client))
            ->filter(fn (array $profile): bool => ConfigurationProtocol::matches(
                ConfigurationProtocol::forJsonProfile($profile), $customConfig->protocols ?? [],
            ))
            ->values()
            ->all();

        return new SubscriptionBuildResult(
            content: json_encode($profiles, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '[]',
            contentType: 'application/json; charset=UTF-8',
            fileExtension: 'json',
            warnings: count($profiles) !== count($nodes)
                ? ['Некоторые узлы не удалось преобразовать в JSON с выбранными протоколами.'] : [],
        );
    }

    /**
     * Builds one combined Xray profile with user-specific outbounds and balancers.
     *
     * @param  array<int, NormalizedNode>  $nodes
     */
    private function buildGroupedCustomConfig(
        array $nodes,
        XrayCustomConfig $customConfig,
        ?string $client,
        string $subscriptionType,
        bool $includeConfigGroup,
        Collection $groups,
        bool $autoGroup,
    ): SubscriptionBuildResult
    {
        $strict = ($customConfig->protocols ?? []) !== []
            || ($customConfig->configuration_type === 'external_subscription' && $customConfig->external_mode === 'combined');
        $groups = $groups->where('is_active', true)->values();
        $groupedNodes = $this->groupedNodes($nodes, $groups);
        $outbounds = $this->groupedOutbounds($groupedNodes, $groups, $strict);
        if ($strict && ($outbounds === null || $outbounds === [] || ! ConfigurationProtocol::matches(
            ConfigurationProtocol::forJsonProfile(['outbounds' => $outbounds]), $customConfig->protocols ?? [],
        ))) {
            return new SubscriptionBuildResult('[]', 'application/json; charset=UTF-8', 'json',
                ['Невозможно объединить выбранные узлы: группа пуста, протокол не поддерживается, либо исходный JSON содержит сложные зависимости.']);
        }
        [$balancers, $fallbackLoopRules, $loopbackOutbounds] = $this->groupedBalancers($groups);
        $routingRules = [
            ...$fallbackLoopRules,
            ...$this->customRoutingBuilder->rules($customConfig->siteRoutings, $groupedNodes, $subscriptionType, $groups->pluck('tag')->all(), fallbackBalancerTag: $autoGroup ? 'external-pool' : null),
        ];
        $base = $customConfig->base_settings ?? [];
        $profile = $this->groupedProfile(
            $customConfig,
            $base,
            $routingRules,
            $balancers,
            $outbounds,
            $loopbackOutbounds,
        );

        $this->appendGroupedObservatory($profile, $groups, $base);
        $this->appendGroupedGeodata($profile, $customConfig, $client);
        if ($includeConfigGroup || in_array($subscriptionType, [
            XrayRouting::SUBSCRIPTION_CONNECT_V2,
            XrayRouting::SUBSCRIPTION_CONNECT_FREE,
        ], true)) {
            $profile = $this->withConfigGroup($profile, null, $customConfig);
        }

        return new SubscriptionBuildResult(
            content: json_encode([$this->profileNormalizer->normalizeProfile($profile, $client)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '[]',
            contentType: 'application/json; charset=UTF-8',
            fileExtension: 'json',
        );
    }

    private function externalPool(XrayCustomConfig $config): XrayCustomConfigOutboundGroup
    {
        $group = new XrayCustomConfigOutboundGroup([
            'name' => 'Объединённая подписка',
            'tag' => 'external-pool',
            'strategy' => 'roundRobin',
            'external_subscription_ids' => $config->external_subscription_ids,
            'is_active' => true,
        ]);
        $group->setRelation('fallbackGroup', null);

        return $group;
    }

    private function groupedOutbounds(array $nodes, Collection $groups, bool $strict = false): ?array
    {
        $outbounds = [];

        foreach ($groups as $group) {
            $groupNodes = $this->filterNodesForTargets(
                $nodes,
                $group->xray_inbound_ids,
                $group->external_subscription_config_ids,
                $group->external_subscription_ids,
                $group->proxy_ids,
            );

            if ($strict && $groupNodes === []) {
                return null;
            }

            foreach ($groupNodes as $index => $node) {
                $outbound = $strict ? $this->safeGroupedOutbound($node) : $this->buildOutboundForNode($node);

                if ($outbound === null) {
                    if ($strict) {
                        return null;
                    }

                    continue;
                }

                $outbound['tag'] = (string) $group->tag.'-'.($index + 1);
                $outbounds[] = $outbound;
            }
        }

        return $outbounds;
    }

    private function safeGroupedOutbound(NormalizedNode $node): ?array
    {
        $profile = $node->meta['json_profile'] ?? null;
        if (! is_array($profile)) {
            return $this->buildOutboundForNode($node);
        }

        $outbounds = collect($profile['outbounds'] ?? [])->filter(
            fn ($outbound) => is_array($outbound) && is_string($outbound['protocol'] ?? null)
                && ! in_array(ConfigurationProtocol::normalize($outbound['protocol']), ConfigurationProtocol::UTILITY, true),
        );
        if ($outbounds->count() !== 1 || ! empty(data_get($profile, 'routing.balancers'))
            || collect($profile['outbounds'] ?? [])->contains('protocol', 'loopback')) {
            return null;
        }

        $outbound = $outbounds->first();
        if (! empty($outbound['proxySettings']) || ! empty(data_get($outbound, 'streamSettings.sockopt.dialerProxy'))) {
            return null;
        }

        return $outbound;
    }

    /** @return array<int, NormalizedNode> */
    private function groupedNodes(array $nodes, Collection $groups): array
    {
        $groupedNodes = [];

        foreach ($groups as $group) {
            foreach ($this->filterNodesForTargets(
                $nodes,
                $group->xray_inbound_ids,
                $group->external_subscription_config_ids,
                $group->external_subscription_ids,
                $group->proxy_ids,
            ) as $node) {
                $groupedNodes[$node->id] = $node;
            }
        }

        return array_values($groupedNodes);
    }

    private function groupedBalancers(Collection $groups): array
    {
        $balancers = [];
        $fallbackLoopRules = [];
        $loopbackOutbounds = [];

        foreach ($groups as $group) {
            $fallback = $group->fallbackGroup;
            // Xray expects balancer strategy settings to be a JSON object,
            // including when the strategy has no options.
            $strategySettings = (object) (is_array($group->strategy_settings)
                ? $group->strategy_settings ?: []
                : []);
            $balancer = [
                'tag' => (string) $group->tag,
                'selector' => [(string) $group->tag.'-'],
                'strategy' => [
                    'type' => $group->strategy?->value ?? (string) $group->strategy,
                    'settings' => $strategySettings ?: (object) [],
                ],
            ];

            if ($fallback !== null && $fallback->is_active) {
                $loopInbound = (string) $group->tag.'-fallback-in';
                $loopTag = (string) $group->tag.'-fallback-loop';
                $balancer['fallbackTag'] = $loopTag;
                $loopbackOutbounds[] = [
                    'protocol' => 'loopback',
                    'tag' => $loopTag,
                    'settings' => ['inboundTag' => $loopInbound],
                ];
                $fallbackLoopRules[] = [
                    'type' => 'field',
                    'inboundTag' => [$loopInbound],
                    'balancerTag' => (string) $fallback->tag,
                ];
            }

            $balancers[] = $balancer;
        }

        return [$balancers, $fallbackLoopRules, $loopbackOutbounds];
    }

    private function routingTypeForNode(NormalizedNode $node, string $subscriptionType): string
    {
        return $node->sourceType === 'external_subscription'
            ? XrayRouting::SUBSCRIPTION_EXTERNAL
            : $subscriptionType;
    }

    private function groupedProfile(
        XrayCustomConfig $customConfig,
        array $base,
        array $routingRules,
        array $balancers,
        array $outbounds,
        array $loopbackOutbounds,
    ): array {
        return [
            ...$base,
            'remarks' => (string) $customConfig->name,
            'log' => $this->settingsProvider->log(),
            'dns' => $this->settingsProvider->dnsFromSettings($customConfig->dnsSettings),
            'routing' => [
                ...(is_array($base['routing'] ?? null) ? $base['routing'] : []),
                'domainStrategy' => (string) data_get($base, 'routing.domainStrategy', 'AsIs'),
                'rules' => $routingRules,
                'balancers' => $balancers,
            ],
            'inbounds' => $base['inbounds'] ?? $this->settingsProvider->inbounds(),
            'outbounds' => [
                ...$outbounds,
                ...$loopbackOutbounds,
                $this->settingsProvider->directOutbound(),
                $this->settingsProvider->blockOutbound(),
            ],
        ];
    }

    private function appendGroupedObservatory(array &$profile, Collection $groups, array $base): void
    {
        $requiresObservatory = $groups->contains(
            fn (XrayCustomConfigOutboundGroup $group): bool => in_array(
                $group->strategy?->value ?? (string) $group->strategy,
                ['leastPing', 'leastLoad'],
                true,
            )
        );

        if (! $requiresObservatory) {
            return;
        }

        $profile['observatory'] = [
            'subjectSelector' => $groups
                ->map(fn (XrayCustomConfigOutboundGroup $group): string => (string) $group->tag.'-')
                ->all(),
            'probeUrl' => 'https://www.google.com/generate_204',
            'probeInterval' => '1m',
            'enableConcurrency' => true,
            ...(is_array($base['observatory'] ?? null) ? $base['observatory'] : []),
        ];
    }

    private function appendGroupedGeodata(array &$profile, XrayCustomConfig $customConfig, ?string $client): void
    {
        $clientKey = in_array($client, ['incy', 'happ', 'v2raytun'], true) ? $client : 'other';
        $geodataId = $customConfig->clientGeodata
            ->firstWhere('client_key', $clientKey)?->geodata_id;
        $geodata = $this->settingsProvider->geodataFromSettings(
            $geodataId === null ? $customConfig->geodata : XrayRoutingGeodata::query()->find($geodataId),
        );

        if ($geodata === null) {
            return;
        }

        $availableOutboundTags = collect($profile['outbounds'])
            ->filter(fn (mixed $outbound): bool => is_array($outbound) && isset($outbound['tag']))
            ->map(fn (array $outbound): string => (string) $outbound['tag'])
            ->all();

        if (! in_array((string) ($geodata['outbound'] ?? ''), $availableOutboundTags, true)) {
            $geodata['outbound'] = $this->settingsProvider->directTag();
        }

        $profile['geodata'] = $geodata;
    }

    /** @return array<int, NormalizedNode> */
    private function filterNodesForTargets(
        array $nodes,
        ?array $inboundIds,
        ?array $externalIds,
        ?array $subscriptionIds,
        ?array $proxyIds,
    ): array
    {
        $inboundIds = array_map('intval', $inboundIds ?? []);
        $externalIds = array_map('intval', $externalIds ?? []);
        $subscriptionIds = array_map('intval', $subscriptionIds ?? []);
        $proxyIds = array_map('intval', $proxyIds ?? []);

        return array_values(array_filter($nodes, function (NormalizedNode $node) use ($inboundIds, $externalIds, $subscriptionIds, $proxyIds): bool {
            $inbound = isset($node->meta['xray_inbound_id']) ? (int) $node->meta['xray_inbound_id'] : null;
            $external = isset($node->meta['external_subscription_config_id']) ? (int) $node->meta['external_subscription_config_id'] : null;
            $subscription = isset($node->meta['external_subscription_id']) ? (int) $node->meta['external_subscription_id'] : null;
            $proxy = isset($node->meta['proxy_id']) ? (int) $node->meta['proxy_id'] : null;

            return ($inbound !== null && in_array($inbound, $inboundIds, true))
                || ($external !== null && in_array($external, $externalIds, true))
                || ($subscription !== null && in_array($subscription, $subscriptionIds, true))
                || ($proxy !== null && in_array($proxy, $proxyIds, true));
        }));
    }

    /** @return array<string, mixed>|null */
    public function buildOutboundForNode(NormalizedNode $node): ?array
    {
        $parsed = $this->parser->parse($node->uri);

        if (! is_array($parsed)) {
            return null;
        }

        $outbound = match ($parsed['protocol']) {
            'vless' => $this->buildVlessOutbound($parsed),
            'trojan' => $this->buildTrojanOutbound($parsed),
            'shadowsocks' => $this->buildShadowsocksOutbound($parsed),
            'wireguard', 'amneziawg' => $this->buildWireGuardOutbound($parsed),
            default => null,
        };

        return $outbound;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildProfile(
        NormalizedNode $node,
        string $subscriptionType,
        ?XrayCustomConfig $customConfig = null,
        ?string $client = null,
        bool $includeConfigGroup = false,
    ): ?array {
        [$xrayInboundId, $externalSubscriptionConfigId, $proxyId] = $this->nodeTargetIds($node);

        if (is_array($node->meta['json_profile'] ?? null)) {
            $profile = $this->buildStoredJsonProfile(
                $node,
                $subscriptionType,
                $customConfig,
                $xrayInboundId,
                $externalSubscriptionConfigId,
                $proxyId,
                $client,
            );

            return $includeConfigGroup
                ? $this->withConfigGroup($profile, $node, $customConfig)
                : $profile;
        }

        $parsed = $this->parser->parse($node->uri);

        if (! is_array($parsed)) {
            return null;
        }

        $proxyOutbound = match ($parsed['protocol']) {
            'vless' => $this->buildVlessOutbound($parsed),
            'trojan' => $this->buildTrojanOutbound($parsed),
            'shadowsocks' => $this->buildShadowsocksOutbound($parsed),
            'wireguard', 'amneziawg' => $this->buildWireGuardOutbound($parsed),
            default => null,
        };

        if ($proxyOutbound === null) {
            return null;
        }

        $proxyOutbound['tag'] = $this->settingsProvider->proxyTag();
        $groupConfig = $customConfig;
        if ($customConfig?->preserve_source_json) {
            $customConfig = null;
        }

        $profile = [
            ...($customConfig?->base_settings ?? []),
            'remarks' => (string) ($node->meta['name'] ?? $node->serverName),
            'log' => $this->settingsProvider->log(),
            'dns' => $customConfig === null
                ? $this->settingsProvider->dns()
                : $this->settingsProvider->dnsFromSettings($customConfig->dnsSettings),
            ...array_filter([
                'geodata' => $customConfig === null
                    ? $this->geodataForNode($node)
                    : $this->settingsProvider->geodataFromSettings($this->geodataForClient($customConfig, $client)),
            ]),
            'routing' => $customConfig === null
                ? $this->settingsProvider->routing($subscriptionType, $xrayInboundId, $externalSubscriptionConfigId, $proxyId)
                : $this->customRouting($customConfig, $subscriptionType, $node),
            'inbounds' => $this->settingsProvider->inbounds(),
            'outbounds' => [
                $proxyOutbound,
                $this->settingsProvider->directOutbound(),
                $this->settingsProvider->blockOutbound(),
            ],
        ];

        return $includeConfigGroup
            ? $this->withConfigGroup($profile, $node, $groupConfig)
            : $profile;
    }

    /** @param array<string, mixed> $profile
     *  @return array<string, mixed>
     */
    private function withConfigGroup(
        array $profile,
        ?NormalizedNode $node,
        ?XrayCustomConfig $customConfig,
    ): array {
        $group = $customConfig?->configGroups->first();
        $reference = $customConfig === null
            ? ($node?->meta['config_group'] ?? null)
            : ($group === null ? null : [
                'id' => (int) $group->id,
                'name' => (string) $group->name,
                'is_default' => (bool) $group->is_default,
                'sort' => (int) $group->sort,
            ]);

        $profile['group'] = $reference;
        $profile['subtitle'] = $customConfig?->subtitle ?? ($node?->meta['subtitle'] ?? null);

        return $profile;
    }

    private function geodataForClient(XrayCustomConfig $customConfig, ?string $client): mixed
    {
        $clientKey = in_array($client, ['incy', 'happ', 'v2raytun'], true) ? $client : 'other';
        $geodataId = $customConfig->clientGeodata
            ->firstWhere('client_key', $clientKey)?->geodata_id;

        return $geodataId === null ? $customConfig->geodata : XrayRoutingGeodata::query()->find($geodataId);
    }

    /** @return array<string, mixed>|null */
    private function geodataForNode(NormalizedNode $node): ?array
    {
        $selectedGeodata = $this->selectedGeodataForNode($node);

        return $selectedGeodata === null
            ? $this->settingsProvider->geodata()
            : $this->geodataAssets->mergeDefaultGeodata($selectedGeodata, $this->settingsProvider->geodata());
    }

    /** @return array<string, mixed>|null */
    private function selectedGeodataForNode(NormalizedNode $node): ?array
    {
        return $this->settingsProvider->geodataFromAssets(
            is_array($node->meta['external_subscription_geodata_assets'] ?? null)
                ? $node->meta['external_subscription_geodata_assets']
                : null,
        );
    }

    private function nodeTargetIds(NormalizedNode $node): array
    {
        return [
            isset($node->meta['xray_inbound_id']) ? (int) $node->meta['xray_inbound_id'] : null,
            isset($node->meta['external_subscription_config_id'])
                ? (int) $node->meta['external_subscription_config_id']
                : null,
            isset($node->meta['proxy_id']) ? (int) $node->meta['proxy_id'] : null,
        ];
    }

    private function buildStoredJsonProfile(
        NormalizedNode $node,
        string $subscriptionType,
        ?XrayCustomConfig $customConfig,
        ?int $xrayInboundId,
        ?int $externalSubscriptionConfigId,
        ?int $proxyId,
        ?string $client = null,
    ): array {
        $profile = [
            ...$node->meta['json_profile'],
            'remarks' => (string) ($node->meta['name'] ?? $node->serverName),
        ];

        if ($customConfig?->preserve_source_json) {
            return $profile;
        }

        if ($customConfig === null) {
            $profileGeodata = is_array($profile['geodata'] ?? null) ? $profile['geodata'] : null;
            $geodata = $this->geodataAssets->resolveExternalGeodata(
                $profileGeodata,
                $this->selectedGeodataForNode($node),
                $this->settingsProvider->geodata(),
                $node->meta['external_subscription_geodata_source'] ?? null,
            );

            unset($profile['geodata']);
            if ($geodata !== null) {
                $profile['geodata'] = $geodata;
            }
        }

        if ($customConfig === null && $this->settingsProvider->hasTargetedRoutingRules(
            $subscriptionType,
            $xrayInboundId,
            $externalSubscriptionConfigId,
            $proxyId,
        )) {
            $profile['routing'] = $this->settingsProvider->routing(
                $subscriptionType,
                $xrayInboundId,
                $externalSubscriptionConfigId,
                $proxyId,
            );
        }

        if ($customConfig !== null) {
            $profile['dns'] = $this->settingsProvider->dnsFromSettings($customConfig->dnsSettings);
            $profile['geodata'] = $this->settingsProvider->geodataFromSettings($this->geodataForClient($customConfig, $client));
            $hasExplicitRoutes = $customConfig->siteRoutings->where('is_active', true)
                ->contains('pivot.mode', XrayCustomConfig::ROUTING_EXPLICIT);
            $primaryProxyTag = $hasExplicitRoutes ? $this->prepareStoredCustomOutbounds($profile) : null;
            $profile['routing'] = $this->customRouting($customConfig, $subscriptionType, $node, $primaryProxyTag);
            $profile = [...($customConfig->base_settings ?? []), ...$profile];
        }

        return $profile;
    }

    private function prepareStoredCustomOutbounds(array &$profile): ?string
    {
        $outbounds = collect($profile['outbounds'] ?? []);
        $tags = $outbounds->pluck('tag');
        $proxyTag = $this->settingsProvider->proxyTag();
        $primaryProxyTag = $tags->contains($proxyTag) ? $proxyTag : $outbounds->first(
            static fn (mixed $outbound): bool => is_array($outbound) && is_string($outbound['tag'] ?? null)
                && ! in_array($outbound['protocol'] ?? null, [null, 'freedom', 'blackhole', 'dns', 'loopback'], true),
        )['tag'] ?? null;

        foreach ([$this->settingsProvider->directOutbound(), $this->settingsProvider->blockOutbound()] as $outbound) {
            if (! $tags->contains($outbound['tag'])) {
                $profile['outbounds'][] = $outbound;
            }
        }

        return $primaryProxyTag;
    }

    /**
     * @param  array<string, mixed>  $profile
     * @return array<string, mixed>
     */
    private function replaceExternalDirectGeodata(array $profile): array
    {
        if (! is_array($profile['routing']['rules'] ?? null)) {
            return $profile;
        }

        $profile['routing']['rules'] = array_map(static function (mixed $rule): mixed {
            if (! is_array($rule)) {
                return $rule;
            }

            $replacements = [
                'domain' => ['geosite:direct' => 'geosite:private'],
                'ip' => ['geoip:direct' => 'geoip:private'],
            ];

            foreach ($replacements as $field => $fieldReplacements) {
                $replace = static fn (mixed $matcher): mixed => is_string($matcher)
                    ? ($fieldReplacements[strtolower(trim($matcher))] ?? $matcher)
                    : $matcher;

                if (is_array($rule[$field] ?? null)) {
                    $rule[$field] = array_map($replace, $rule[$field]);
                } elseif (is_string($rule[$field] ?? null)) {
                    $rule[$field] = implode(',', array_map($replace, explode(',', $rule[$field])));
                }
            }

            return $rule;
        }, $profile['routing']['rules']);

        return $profile;
    }

    private function customRouting(
        XrayCustomConfig $customConfig,
        string $subscriptionType,
        NormalizedNode $node,
        ?string $proxyTag = null,
    ): array {
        return [
            'domainStrategy' => (string) data_get($customConfig->base_settings, 'routing.domainStrategy', 'AsIs'),
            'rules' => $this->customRoutingBuilder->rules($customConfig->siteRoutings, [$node], $subscriptionType, proxyTag: $proxyTag),
        ];
    }

    /**
     * @param  array<string, mixed>  $parsed
     * @return array<string, mixed>
     */
    private function buildVlessOutbound(array $parsed): array
    {
        $outbound = [
            'protocol' => 'vless',
            'settings' => [
                'vnext' => [[
                    'address' => $parsed['server'],
                    'port' => $parsed['port'],
                    'users' => [[
                        'id' => $parsed['uuid'],
                        'encryption' => $parsed['encryption'] !== '' ? $parsed['encryption'] : 'none',
                        'level' => 8,
                    ]],
                ]],
            ],
        ];

        if ($parsed['flow'] !== '') {
            $outbound['settings']['vnext'][0]['users'][0]['flow'] = $parsed['flow'];
        }

        $streamSettings = [
            'network' => $this->normalizeVlessNetwork((string) $parsed['transport']),
            'security' => $parsed['security'] !== '' ? $parsed['security'] : 'none',
        ];

        if ($parsed['security'] === 'tls') {
            $streamSettings['tlsSettings'] = array_filter([
                'serverName' => $parsed['sni'] !== '' ? $parsed['sni'] : null,
                'fingerprint' => $parsed['fp'] !== '' ? $parsed['fp'] : null,
                'alpn' => ($parsed['alpn'] ?? []) !== [] ? $parsed['alpn'] : null,
                'allowInsecure' => false,
            ], fn (mixed $value) => $value !== null);
        }

        if ($parsed['security'] === 'reality') {
            $streamSettings['realitySettings'] = array_filter([
                'show' => false,
                'serverName' => $parsed['sni'] !== '' ? $parsed['sni'] : null,
                'fingerprint' => $parsed['fp'] !== '' ? $parsed['fp'] : null,
                'publicKey' => $parsed['pbk'] !== '' ? $parsed['pbk'] : null,
                'shortId' => $parsed['sid'] !== '' ? $parsed['sid'] : null,
                'spiderX' => $parsed['spx'] !== '' ? $parsed['spx'] : '/',
            ], fn (mixed $value) => $value !== null);
        }

        $transportSettings = $this->buildTransportSettings($parsed);

        if ($transportSettings !== []) {
            $streamSettings = [...$streamSettings, ...$transportSettings];
        }

        $outbound['streamSettings'] = $streamSettings;

        return $outbound;
    }

    /**
     * @param  array<string, mixed>  $parsed
     * @return array<string, mixed>
     */
    private function buildTrojanOutbound(array $parsed): array
    {
        $outbound = [
            'protocol' => 'trojan',
            'settings' => [
                'servers' => [[
                    'address' => $parsed['server'],
                    'port' => $parsed['port'],
                    'password' => $parsed['password'],
                    'level' => 8,
                ]],
            ],
        ];

        $streamSettings = [
            'network' => $this->normalizeVlessNetwork((string) $parsed['transport']),
            'security' => $parsed['security'] !== '' ? $parsed['security'] : 'tls',
        ];

        if ($parsed['security'] !== 'none') {
            $streamSettings['tlsSettings'] = array_filter([
                'serverName' => $parsed['sni'] !== '' ? $parsed['sni'] : null,
                'alpn' => ($parsed['alpn'] ?? []) !== [] ? $parsed['alpn'] : null,
                'allowInsecure' => false,
            ], fn (mixed $value) => $value !== null);
        }

        $transportSettings = $this->buildTransportSettings($parsed);

        if ($transportSettings !== []) {
            $streamSettings = [...$streamSettings, ...$transportSettings];
        }

        $outbound['streamSettings'] = $streamSettings;

        return $outbound;
    }

    /**
     * @param  array<string, mixed>  $parsed
     * @return array<string, mixed>
     */
    private function buildShadowsocksOutbound(array $parsed): array
    {
        return [
            'protocol' => 'shadowsocks',
            'settings' => [
                'servers' => [[
                    'address' => $parsed['server'],
                    'port' => $parsed['port'],
                    'method' => $parsed['method'],
                    'password' => $parsed['password'],
                    'level' => 8,
                ]],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $parsed
     * @return array<string, mixed>
     */
    private function buildWireGuardOutbound(array $parsed): array
    {
        $peer = array_filter([
            'publicKey' => $parsed['public_key'],
            'preSharedKey' => $parsed['preshared_key'] !== '' ? $parsed['preshared_key'] : null,
            'endpoint' => sprintf('%s:%d', $parsed['server'], (int) $parsed['port']),
            'keepAlive' => $parsed['keepalive'] > 0 ? $parsed['keepalive'] : null,
        ], fn (mixed $value) => $value !== null);

        return [
            'protocol' => 'wireguard',
            'settings' => array_filter([
                'secretKey' => $parsed['private_key'],
                'address' => $this->splitCsv((string) ($parsed['address'] ?? '')),
                'mtu' => $parsed['mtu'] > 0 ? $parsed['mtu'] : null,
                'peers' => [$peer],
                'reserved' => ($reserved = $this->parseReserved((string) ($parsed['reserved'] ?? ''))) !== [] ? $reserved : null,
                'amnezia' => ($parsed['amnezia'] ?? []) !== [] ? $parsed['amnezia'] : null,
            ], fn (mixed $value) => $value !== null),
        ];
    }

    /**
     * @param  array<string, mixed>  $parsed
     * @return array<string, mixed>
     */
    private function buildTransportSettings(array $parsed): array
    {
        return match ($parsed['transport']) {
            'ws' => [
                'wsSettings' => array_filter([
                    'path' => $parsed['path'] !== '' ? $parsed['path'] : '/',
                    'headers' => $parsed['host'] !== '' ? ['Host' => $parsed['host']] : null,
                ], fn (mixed $value) => $value !== null),
            ],
            'grpc' => [
                'grpcSettings' => array_filter([
                    'serviceName' => $parsed['service_name'] !== '' ? $parsed['service_name'] : 'grpc',
                ], fn (mixed $value) => $value !== null),
            ],
            'http', 'h2' => [
                'httpSettings' => array_filter([
                    'host' => $parsed['host'] !== '' ? [$parsed['host']] : null,
                    'path' => $parsed['path'] !== '' ? $parsed['path'] : '/',
                ], fn (mixed $value) => $value !== null),
            ],
            'xhttp' => [
                'xhttpSettings' => array_filter([
                    'host' => $parsed['host'],
                    'mode' => $parsed['mode'] !== '' ? $parsed['mode'] : null,
                    'path' => $parsed['path'] !== '' ? $parsed['path'] : '/',
                    'extra' => $parsed['extra'] !== '' ? $parsed['extra'] : null,
                    'xPaddingBytes' => $parsed['x_padding_bytes'] !== '' ? $parsed['x_padding_bytes'] : null,
                ], fn (mixed $value) => $value !== null),
            ],
            default => [],
        };
    }

    private function normalizeVlessNetwork(string $transport): string
    {
        return match ($transport) {
            'h2' => 'http',
            default => $transport !== '' ? $transport : 'tcp',
        };
    }

    /**
     * @return array<int, string>
     */
    private function splitCsv(string $value): array
    {
        return collect(explode(',', $value))
            ->map(fn (string $item) => trim($item))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @return array<int, int>
     */
    private function parseReserved(string $value): array
    {
        return collect(explode(',', $value))
            ->map(fn (string $item) => trim($item))
            ->filter(fn (string $item) => $item !== '' && is_numeric($item))
            ->map(fn (string $item) => (int) $item)
            ->values()
            ->all();
    }
}
