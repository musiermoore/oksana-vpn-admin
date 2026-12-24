<?php

declare(strict_types=1);

namespace App\Services\Subscriptions;

use App\DTOs\Subscription\NormalizedNode;
use App\Models\XrayCustomConfig;

final class ConfigurationSourceSelector
{
    /** @param list<NormalizedNode> $nodes
     * @return list<NormalizedNode>
     */
    public function select(array $nodes, XrayCustomConfig $config): array
    {
        [$inbounds, $configs, $subscriptions, $proxies] = match ($config->configuration_type) {
            'inbound' => [$config->xray_inbound_ids, [], [], []],
            'proxy' => [[], [], [], $config->proxy_ids],
            'external_subscription' => [[], [], $config->external_subscription_ids, []],
            default => [$config->xray_inbound_ids, $config->external_subscription_config_ids,
                $config->external_subscription_ids, $config->proxy_ids],
        };

        return $this->filterProtocols(self::selectTargets($nodes, $inbounds, $configs, $subscriptions, $proxies), $config);
    }

    /**
     * Source identity is distinct from the relationship to the underlying inbound.
     * A proxy node retains its inbound metadata for routing, but is selected only by proxy ID.
     *
     * @param list<NormalizedNode> $nodes
     * @return list<NormalizedNode>
     */
    public static function selectTargets(
        array $nodes,
        ?array $inboundIds,
        ?array $externalIds,
        ?array $subscriptionIds,
        ?array $proxyIds,
    ): array {
        $inbounds = array_map('intval', $inboundIds ?? []);
        $external = array_map('intval', $externalIds ?? []);
        $subscriptions = array_map('intval', $subscriptionIds ?? []);
        $proxies = array_map('intval', $proxyIds ?? []);

        return array_values(array_filter($nodes, static function (NormalizedNode $node) use ($inbounds, $external, $subscriptions, $proxies): bool {
            if (isset($node->meta['proxy_id'])) {
                return self::matches($node, 'proxy_id', $proxies);
            }

            return self::matches($node, 'xray_inbound_id', $inbounds)
                || self::matches($node, 'external_subscription_id', $subscriptions)
                || self::matches($node, 'external_subscription_config_id', $external);
        }));
    }

    /** @param list<NormalizedNode> $nodes
     * @return list<NormalizedNode>
     */
    public function filterProtocols(array $nodes, XrayCustomConfig $config): array
    {
        return array_values(array_filter($nodes, fn (NormalizedNode $node): bool => ConfigurationProtocol::matches(
            ConfigurationProtocol::forNode($node, $config->output_format), $config->protocols ?? [],
        )));
    }

    /** @param list<NormalizedNode> $nodes
     * @return list<NormalizedNode>
     */
    public function uriNodes(array $nodes, XrayCustomConfig $config): array
    {
        $selected = array_values(array_filter($this->select($nodes, $config),
            static fn (NormalizedNode $node): bool => in_array($node->protocol, ['vless', 'trojan', 'shadowsocks', 'wireguard', 'amneziawg', 'vmess', 'hysteria2', 'hysteria'], true)
                && preg_match('/^[a-z][a-z0-9+.-]*:\/\//i', $node->uri) === 1));

        return array_map(fn (NormalizedNode $node): NormalizedNode => $this->withProfileMetadata($node, $config, count($selected) > 1), $selected);
    }

    public function withProfileMetadata(NormalizedNode $node, XrayCustomConfig $config, bool $multiple = false): NormalizedNode
    {
        $group = $config->configGroups->first();

        return new NormalizedNode(
            $node->id, $node->serverName, $node->sortGroupOrder, $node->sortItemOrder,
            $node->protocol, $node->transport, $node->uri, $node->serverId, $node->configId,
            $node->sourceType, $node->sortServerName,
            [
                ...$node->meta,
                'name' => in_array($config->configuration_type, ['inbound', 'proxy'], true)
                    ? ($multiple ? $config->name.' · '.($node->meta['name'] ?? $node->serverName) : $config->name)
                    : ($node->meta['name'] ?? $node->serverName),
                'subtitle' => $config->subtitle ?? $node->meta['subtitle'] ?? null,
                'config_group' => $group ? $group->only(['id', 'name', 'sort', 'is_default']) : null,
                'configuration_group_override' => true,
            ],
        );
    }

    private static function matches(NormalizedNode $node, string $key, array $ids): bool
    {
        return isset($node->meta[$key]) && in_array((int) $node->meta[$key], $ids, true);
    }
}
