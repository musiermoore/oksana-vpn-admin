<?php

declare(strict_types=1);

namespace App\Services\Subscriptions\Builders;

use App\DTOs\Subscription\NormalizedNode;
use App\Models\XrayCustomConfig;
use App\Models\XrayRouting;
use App\Services\Subscriptions\ConnectJsonProfileSettingsProvider;
use App\Support\XrayRuleMatchers;
use Illuminate\Support\Collection;

class XrayCustomRoutingBuilder
{
    public function __construct(private readonly ConnectJsonProfileSettingsProvider $settings) {}

    /**
     * @param  list<NormalizedNode>  $nodes
     * @param  list<string>|null  $groupTags  Null for profiles built per node.
     * @return list<array<string, mixed>>
     */
    public function rules(
        Collection $routings,
        array $nodes,
        string $subscriptionType,
        ?array $groupTags = null,
        ?string $proxyTag = null,
        ?string $fallbackBalancerTag = null,
    ): array {
        $rules = [];
        $hasCatchAll = false;
        foreach ($routings->where('is_active', true) as $routing) {
            $resolved = $this->routingRules($routing, $nodes, $subscriptionType, $groupTags, $proxyTag, $fallbackBalancerTag);
            if ($routing->pivot->mode !== XrayCustomConfig::ROUTING_TARGETED || $fallbackBalancerTag !== null) {
                $hasCatchAll = $hasCatchAll || array_any($resolved, $this->isCatchAll(...));
            }
            $rules = [...$rules, ...$resolved];
        }

        if ($groupTags !== null && ! $hasCatchAll) {
            $rules[] = ['type' => 'field', 'network' => 'tcp,udp', ...($fallbackBalancerTag !== null
                ? ['balancerTag' => $fallbackBalancerTag]
                : ['outboundTag' => $this->settings->directTag()])];
        }

        return $rules;
    }

    private function routingRules(
        XrayRouting $routing,
        array $nodes,
        string $subscriptionType,
        ?array $groupTags,
        ?string $proxyTag,
        ?string $fallbackBalancerTag,
    ): array {
        $mode = $routing->pivot->mode;
        if ($mode === XrayCustomConfig::ROUTING_GROUPED && $groupTags === null) {
            return [];
        }

        if ($mode === XrayCustomConfig::ROUTING_TARGETED) {
            return $this->matchesLegacyTargets($routing, $nodes, $subscriptionType, $groupTags !== null)
                ? [$this->legacyRule($routing, $fallbackBalancerTag)]
                : [];
        }

        $siteRules = $routing->outbound === null
            ? $routing->rules
            : [$routing->toXrayRule('direct', 'proxy', 'block')];
        $rules = [];
        foreach ($siteRules as $rule) {
            $resolved = $this->resolveTarget($rule, $mode, $groupTags, $proxyTag);
            if ($resolved !== null) {
                $rules[] = $this->normalizeRule($resolved);
            }
        }

        return $rules;
    }

    private function legacyRule(XrayRouting $routing, ?string $fallbackBalancerTag): array
    {
        $rule = XrayRuleMatchers::sort($routing->toXrayRule(
            $this->settings->directTag(),
            $this->settings->proxyTag(),
            $this->settings->blockTag(),
        ));
        if ($fallbackBalancerTag === null) {
            return $rule;
        }

        if (($rule['outboundTag'] ?? null) === $this->settings->proxyTag()) {
            unset($rule['outboundTag']);
            $rule['balancerTag'] = $fallbackBalancerTag;
        }

        return $this->normalizeRule($rule);
    }

    private function isCatchAll(array $rule): bool
    {
        return array_diff_key($rule, array_flip(['type', 'outboundTag', 'balancerTag'])) === ['network' => 'tcp,udp'];
    }

    private function matchesLegacyTargets(XrayRouting $routing, array $nodes, string $subscriptionType, bool $grouped): bool
    {
        return array_any($nodes, function (NormalizedNode $node) use ($routing, $subscriptionType, $grouped): bool {
            $scope = $node->sourceType === 'external_subscription' ? XrayRouting::SUBSCRIPTION_EXTERNAL : $subscriptionType;

            return $routing->appliesTo($scope) && ((! $grouped && $routing->is_global) || $routing->appliesToAnyTargetWithProxy(
                isset($node->meta['xray_inbound_id']) ? (int) $node->meta['xray_inbound_id'] : null,
                isset($node->meta['external_subscription_config_id']) ? (int) $node->meta['external_subscription_config_id'] : null,
                isset($node->meta['proxy_id']) ? (int) $node->meta['proxy_id'] : null,
            ));
        });
    }

    private function resolveTarget(array $rule, string $mode, ?array $groupTags, ?string $proxyTag): ?array
    {
        if (isset($rule['balancerTag'])) {
            return $mode === XrayCustomConfig::ROUTING_GROUPED || in_array($rule['balancerTag'], $groupTags ?? [], true)
                ? $rule
                : null;
        }

        $tag = $rule['outboundTag'];
        if ($tag === 'proxy' && $groupTags !== null && $mode === XrayCustomConfig::ROUTING_EXPLICIT) {
            unset($rule['outboundTag']);

            return isset($groupTags[0]) ? [...$rule, 'balancerTag' => $groupTags[0]] : null;
        }

        $rule['outboundTag'] = match ($tag) {
            'direct' => $this->settings->directTag(),
            'block', 'blocked' => $this->settings->blockTag(),
            'proxy' => $proxyTag ?? $this->settings->proxyTag(),
            default => $tag,
        };

        return $rule;
    }

    private function normalizeRule(array $rule): array
    {
        $domains = is_array($rule['domain'] ?? null)
            ? $rule['domain']
            : (is_string($rule['domain'] ?? null) ? explode(',', $rule['domain']) : []);
        $geoipDomains = array_values(array_filter(
            $domains,
            static fn (mixed $domain): bool => is_string($domain) && str_starts_with($domain, 'geoip:'),
        ));

        if ($geoipDomains !== []) {
            $rule['domain'] = array_values(array_diff($domains, $geoipDomains));
            $rule['ip'] = array_values(array_unique([
                ...(is_array($rule['ip'] ?? null) ? $rule['ip'] : []),
                ...$geoipDomains,
            ]));
            if ($rule['domain'] === []) {
                unset($rule['domain']);
            }
        }

        $networks = is_array($rule['network'] ?? null)
            ? $rule['network']
            : (is_string($rule['network'] ?? null) ? explode(',', $rule['network']) : []);
        if ($networks !== []) {
            $networks = array_values(array_unique(array_filter(
                array_map(static fn (mixed $network): string => trim((string) $network), $networks),
                static fn (string $network): bool => $network !== '',
            )));
            sort($networks);
            $rule['network'] = implode(',', $networks);
        }

        return ['type' => 'field', ...XrayRuleMatchers::sort($rule)];
    }
}
