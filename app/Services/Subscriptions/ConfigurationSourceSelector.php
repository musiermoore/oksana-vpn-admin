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
        $selected = array_values(array_filter($nodes, fn (NormalizedNode $node): bool => match ($config->configuration_type) {
            'inbound' => ! isset($node->meta['proxy_id']) && $this->matches($node, 'xray_inbound_id', $config->xray_inbound_ids),
            'proxy' => $this->matches($node, 'proxy_id', $config->proxy_ids),
            'external_subscription' => $this->matches($node, 'external_subscription_id', $config->external_subscription_ids),
            default => $this->matches($node, 'xray_inbound_id', $config->xray_inbound_ids)
                || $this->matches($node, 'proxy_id', $config->proxy_ids)
                || $this->matches($node, 'external_subscription_id', $config->external_subscription_ids)
                || $this->matches($node, 'external_subscription_config_id', $config->external_subscription_config_ids),
        }));

        return $this->filterProtocols($selected, $config);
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

    private function matches(NormalizedNode $node, string $key, ?array $ids): bool
    {
        return isset($node->meta[$key]) && in_array((int) $node->meta[$key], array_map('intval', $ids ?? []), true);
    }
}
